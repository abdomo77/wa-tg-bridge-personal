<?php

namespace Tests\Feature;

use App\Enums\BotStatus;
use App\Models\MessageEvent;
use App\Models\TelegramBot;
use App\Models\User;
use App\Models\WhatsappIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakeProviders;
use Tests\TestCase;

class OnboardingAndIsolationTest extends TestCase
{
    use FakeProviders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeProviders();
    }

    public function test_full_onboarding_flow_through_webhooks(): void
    {
        $user = User::factory()->create(['email' => 'alice@example.com', 'password' => 'secret-pass-123']);
        $this->postJson('/api/auth/login', ['email' => 'alice@example.com', 'password' => 'secret-pass-123'])->assertOk();

        // 2-3. Phone + verification code sent FROM the user's WhatsApp to the platform number
        $res = $this->postJson('/api/whatsapp/verification', ['phone' => '+201000000001'])->assertOk();
        $this->assertStringStartsWith('https://wa.me/15550001111?text=VERIFY', $res->json('wa_link'));
        $this->postWhatsApp([$this->waMessage('201000000001', $res->json('message'))]);
        $this->assertTrue(WhatsappIdentity::query()->where('user_id', $user->id)->first()->isVerified());

        // 4-6. Bot username -> challenge -> bot answers with code through bot-to-bot messaging
        $this->botDirectory['aliceassistantbot'] = 111111;
        $res = $this->postJson('/api/telegram/bots', ['username' => '@AliceAssistantBot'])->assertCreated();
        $this->assertNull($res->json('probe_error'));
        $code = $res->json('code');
        $this->botReply(111111, 'AliceAssistantBot', ['text' => "verification: {$code}"]);
        $bot = TelegramBot::query()->find($res->json('bot.id'));
        $this->assertSame(BotStatus::Verified, $bot->status);
        $this->assertSame(111111, $bot->telegram_id);

        // 7. Activation requires consent
        $this->postJson('/api/bridge/activate', ['telegram_bot_id' => $bot->id])->assertUnprocessable();
        $this->postJson('/api/bridge/activate', ['telegram_bot_id' => $bot->id, 'consent' => true])->assertOk();
        $this->getJson('/api/bridge')->assertJsonPath('step', 'done')->assertJsonPath('connection.status', 'active');

        // 8. Messages flow
        $this->postWhatsApp([$this->waMessage('201000000001', 'it works')]);
        $this->assertSame('111111', collect($this->telegramSends())->last()[1]);
    }

    public function test_public_registration_is_disabled(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'X', 'email' => 'x@example.com', 'password' => 'secret-pass-123', 'password_confirmation' => 'secret-pass-123',
        ])->assertNotFound();
        $this->assertDatabaseMissing('users', ['email' => 'x@example.com']);
    }

    public function test_wrong_verification_code_does_not_verify(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->postJson('/api/whatsapp/verification', ['phone' => '+201000000001'])->assertOk();
        $this->postWhatsApp([$this->waMessage('201000000001', 'VERIFY ZZZZZZ')]);
        $this->assertFalse(WhatsappIdentity::query()->first()->isVerified());
    }

    public function test_expired_verification_code_is_rejected(): void
    {
        $user = User::factory()->create();
        $code = $this->actingAs($user)->postJson('/api/whatsapp/verification', ['phone' => '+201000000001'])->json('message');
        $this->travel(11)->minutes();
        $this->postWhatsApp([$this->waMessage('201000000001', $code)]);
        $this->assertFalse(WhatsappIdentity::query()->first()->isVerified());
    }

    public function test_bot_challenge_cannot_be_completed_by_a_different_bot(): void
    {
        $user = User::factory()->create();
        $this->botDirectory['aliceassistantbot'] = 111111;
        $code = $this->actingAs($user)->postJson('/api/telegram/bots', ['username' => 'AliceAssistantBot'])->json('code');
        // Another bot (different username in Telegram's authenticated sender object) replays the code.
        $this->botReply(999, 'EvilBot', ['text' => $code]);
        $this->assertSame(BotStatus::Pending, TelegramBot::query()->first()->status);
    }

    public function test_missing_bot_to_bot_support_gives_compatibility_error(): void
    {
        $user = User::factory()->create();
        // Unknown username => Telegram answers "chat not found" (bot missing or bot-to-bot disabled)
        $res = $this->actingAs($user)->postJson('/api/telegram/bots', ['username' => 'NoB2BBot'])->assertCreated();
        $this->assertSame('bot_not_found_or_b2b_disabled', $res->json('probe_error'));
    }

    public function test_connection_test_round_trip(): void
    {
        ['user' => $user, 'bot' => $bot] = $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        app(\App\Bridge\Services\ConnectionManager::class)->pause($user->connections()->first());
        $this->actingAs($user)->postJson("/api/telegram/bots/{$bot->id}/test")->assertOk();
        $this->assertSame('sendMessage', $this->telegramSends()[0][0]);

        $this->travel(2)->seconds();
        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'pong']);
        $this->assertTrue($bot->fresh()->test_passed_at->gte($bot->fresh()->test_started_at));
        $this->assertCount(0, $this->whatsappSends()); // test replies are not forwarded
    }

    public function test_token_verified_bot_can_pass_the_test_before_activation(): void
    {
        $user = User::factory()->create(['transfer_consent_at' => now()]);
        WhatsappIdentity::query()->create(['user_id' => $user->id, 'phone_e164' => '+201000000001', 'wa_id' => '201000000001', 'verified_at' => now()]);
        $this->botDirectory['tokenbot'] = 777;
        $bot = TelegramBot::query()->create(['user_id' => $user->id, 'username' => 'TokenBot', 'status' => 'pending']);

        $this->actingAs($user)->postJson("/api/telegram/bots/{$bot->id}/token", ['token' => self::TG_TOKEN])->assertOk();
        $this->assertNull($bot->fresh()->test_passed_at);
        $this->postJson('/api/bridge/activate', ['telegram_bot_id' => $bot->id, 'consent' => true])->assertUnprocessable();

        $this->postJson("/api/telegram/bots/{$bot->id}/test")->assertOk();
        $this->botReply(777, 'TokenBot', ['text' => 'pong']);
        $this->assertNotNull($bot->fresh()->test_passed_at);
        $this->assertCount(0, $this->whatsappSends()); // test replies never reach WhatsApp

        $this->postJson('/api/bridge/activate', ['telegram_bot_id' => $bot->id, 'consent' => true])->assertOk();
    }

    public function test_username_taken_over_by_another_bot_pauses_the_connection(): void
    {
        ['conn' => $conn, 'bot' => $bot] = $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        if (config('bridge.telegram.address_mode') !== 'username') {
            $this->markTestSkipped('Only relevant when addressing by @username.');
        }
        // @AliceAssistantBot now resolves to a different bot.
        $this->botDirectory['aliceassistantbot'] = 999999;
        $this->postWhatsApp([$this->waMessage('201000000001', 'who gets this?')]);

        $this->assertSame('paused', $conn->fresh()->status->value);
        $this->assertSame('bot_identity_changed', $bot->fresh()->last_error);
        $this->assertSame('destination_mismatch', \App\Models\MessageEvent::query()->first()->error_code);
        // Further messages are not sent anywhere.
        $before = count($this->telegramSends());
        $this->postWhatsApp([$this->waMessage('201000000001', 'second')]);
        $this->assertCount($before, $this->telegramSends());
    }

    /* ============ Tenant isolation (mandatory) ============ */

    public function test_account_deletion_removes_tenant_data(): void
    {
        $a = $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $this->postWhatsApp([$this->waMessage('201000000001', 'x')]);
        $this->actingAs($a['user'])->deleteJson('/api/account', ['password' => 'password'])->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $a['user']->id]);
        $this->assertSame(0, MessageEvent::query()->count());
        $this->assertSame(0, WhatsappIdentity::query()->count());
        // The bot is free again; nothing routes to the deleted user.
        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'anyone?']);
        $this->assertCount(0, collect($this->whatsappSends())->where('to', '201000000001')->where('type', 'text')->filter(fn ($m) => $m['text']['body'] === 'anyone?'));
    }
}
