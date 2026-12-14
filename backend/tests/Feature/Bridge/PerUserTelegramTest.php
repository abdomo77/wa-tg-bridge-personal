<?php

namespace Tests\Feature\Bridge;

use App\Enums\BotStatus;
use App\Models\MessageEvent;
use App\Models\TelegramBot;
use App\Models\User;
use App\Models\WhatsappIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeProviders;
use Tests\TestCase;

/**
 * Telegram account mode: the owner links their OWN Telegram account (baileys-service, MOCKED at HTTP level
 * here), which talks to any bot like a person. Users also pick Telegram or Slack as their destination.
 * Live behaviour needs real logins and is not covered by these tests.
 */
class PerUserTelegramTest extends TestCase
{
    use FakeProviders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeProviders();
        $this->useTelegramAccountDriver();
    }

    private function verifiedUser(bool $withAccount = true, string $waId = '201000000009'): User
    {
        $user = User::factory()->create(['transfer_consent_at' => now()]);
        WhatsappIdentity::query()->create(['user_id' => $user->id, 'phone_e164' => '+'.$waId, 'wa_id' => $waId, 'verified_at' => now(), 'last_inbound_at' => now()]);
        if ($withAccount) {
            $this->linkedTelegramAccount($user);
        }

        return $user;
    }

    public function test_any_public_bot_is_linked_by_username_without_challenge_or_token(): void
    {
        $this->botDirectory['helperbot'] = 818181;
        $user = $this->verifiedUser();
        $res = $this->actingAs($user)->postJson('/api/telegram/bots', ['username' => '@HelperBot'])->assertCreated();

        $this->assertNull($res->json('code'));
        $bot = TelegramBot::query()->where('user_id', $user->id)->first();
        $this->assertSame([BotStatus::Verified, 818181, 'user_account', 'telegram', $user->telegramAccount->id],
            [$bot->status, $bot->telegram_id, $bot->verification_method, $bot->platform, $bot->telegram_account_id]);
        $this->assertSame([], $this->accountSends()); // nothing was sent to the bot just to link it
        $this->assertSame('account', $this->getJson('/api/bridge')->json('telegram_mode'));
    }

    public function test_full_onboarding_test_and_activation_in_account_mode(): void
    {
        $this->botDirectory['helperbot'] = 818181;
        $user = $this->verifiedUser();
        $this->actingAs($user);
        $botId = $this->postJson('/api/telegram/bots', ['username' => 'HelperBot'])->assertCreated()->json('bot.id');

        $this->postJson("/api/telegram/bots/{$botId}/test")->assertOk();
        $this->assertSame(['@HelperBot', '/start'], [$this->accountSends()[0]['to'], $this->accountSends()[0]['text']]);

        $this->accountBotReply(818181, 'HelperBot', ['text' => 'Welcome! How can I help?'])->assertOk();
        $this->assertNotNull(TelegramBot::query()->find($botId)->test_passed_at);
        $this->assertSame([], $this->whatsappSends()); // the test reply is not forwarded to WhatsApp

        $this->postJson('/api/bridge/activate', ['telegram_bot_id' => $botId, 'consent' => true])->assertSuccessful();
        $this->assertSame('done', $this->getJson('/api/bridge')->json('step'));
    }

    public function test_people_and_unknown_usernames_are_rejected(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user)->postJson('/api/telegram/bots', ['username' => 'SomePersonBot'])->assertStatus(422);
        $this->botDirectory = [];
        $this->providerOverrides['baileys'] = fn ($r) => str_ends_with($r->url(), '/chat')
            ? \Illuminate\Support\Facades\Http::response(['id' => 4242, 'username' => 'SomePersonBot', 'is_bot' => false]) : null;
        $this->actingAs($user)->postJson('/api/telegram/bots', ['username' => 'SomePersonBot'])->assertStatus(422)->assertJsonValidationErrors('username');
    }

    public function test_round_trip_whatsapp_to_bot_and_back_through_the_account(): void
    {
        $alice = $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $this->postWhatsApp([$this->waMessage('201000000001', 'hi assistant', 'wamid.Q1')])->assertOk();

        $send = $this->accountSends()[0];
        $this->assertSame(['@AliceAssistantBot', 'text', 'hi assistant'], [$send['to'], $send['type'], $send['text']]);
        $tgId = MessageEvent::query()->where('direction', 'wa_to_tg')->value('provider_message_id');

        $this->accountBotReply(111111, 'AliceAssistantBot', ['text' => 'hello human', 'reply_to_message' => ['message_id' => (int) $tgId]])->assertOk();
        $wa = $this->whatsappSends()[0];
        $this->assertSame(['201000000001', 'hello human'], [$wa['to'], $wa['text']['body']]);
        $this->assertSame('wamid.Q1', $wa['context']['message_id']); // reply threading survives
    }

    public function test_media_from_whatsapp_is_uploaded_to_the_account_and_sent(): void
    {
        $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $this->postWhatsApp([$this->waMessage('201000000001', '', null, ['type' => 'audio', 'audio' => ['id' => 'MEDIA1', 'mime_type' => 'audio/ogg', 'voice' => true]])])->assertOk();

        $send = $this->accountSends()[0];
        $this->assertSame('voice', $send['type']);
        $this->assertNotEmpty($send['mediaId']);
    }

    public function test_account_webhook_requires_signature_and_account_mode(): void
    {
        $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $this->accountBotReply(111111, 'AliceAssistantBot', ['text' => 'x'], 'sha256=bad')->assertStatus(401);
        config(['bridge.telegram.driver' => 'bot']);
        $this->accountBotReply(111111, 'AliceAssistantBot', ['text' => 'x'])->assertStatus(401);
        $this->assertSame([], $this->whatsappSends());
    }

    public function test_bot_reaction_on_a_forwarded_message_is_mirrored_on_whatsapp(): void
    {
        $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $this->postWhatsApp([$this->waMessage('201000000001', 'all good', 'wamid.Q1')])->assertOk();
        $tgId = (int) MessageEvent::query()->where('direction', 'wa_to_tg')->value('provider_message_id');

        $this->accountBotReaction(111111, 'AliceAssistantBot', $tgId, [['type' => 'emoji', 'emoji' => '👍']])->assertOk();
        $this->accountBotReaction(111111, 'AliceAssistantBot', $tgId, [], [['type' => 'emoji', 'emoji' => '👍']])->assertOk();

        $wa = $this->whatsappSends();
        $this->assertCount(2, $wa);
        $this->assertSame(['201000000001', 'reaction', ['message_id' => 'wamid.Q1', 'emoji' => '👍']], [$wa[0]['to'], $wa[0]['type'], $wa[0]['reaction']]);
        $this->assertSame('', $wa[1]['reaction']['emoji']); // reaction removed
        $this->assertSame(1, MessageEvent::query()->count()); // reactions are not logged as messages
    }

    public function test_unsupported_unmapped_or_foreign_reactions_are_ignored(): void
    {
        $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $this->postWhatsApp([$this->waMessage('201000000001', 'hi', 'wamid.Q1')]);
        $tgId = (int) MessageEvent::query()->where('direction', 'wa_to_tg')->value('provider_message_id');

        $this->accountBotReaction(111111, 'AliceAssistantBot', $tgId, [['type' => 'custom_emoji', 'custom_emoji_id' => '5']])->assertOk();
        $this->accountBotReaction(111111, 'AliceAssistantBot', 987654, [['type' => 'emoji', 'emoji' => '🔥']])->assertOk();
        $this->accountBotReaction(222222, 'BobAssistantBot', $tgId, [['type' => 'emoji', 'emoji' => '🔥']], [], 2)->assertOk(); // other user's bot
        $this->accountBotReaction(222222, 'BobAssistantBot', $tgId, [['type' => 'emoji', 'emoji' => '🔥']])->assertOk(); // not this account's bot
        $this->accountBotReaction(999999, 'RandomBot', $tgId, [['type' => 'emoji', 'emoji' => '🔥']])->assertOk();

        $this->assertSame([], $this->whatsappSends());
    }

    public function test_reaction_on_a_bot_reply_goes_to_our_own_whatsapp_message_with_baileys(): void
    {
        $this->useBaileysDriver();
        $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $this->accountBotReply(111111, 'AliceAssistantBot', ['text' => 'answer'])->assertOk();
        $reply = MessageEvent::query()->where('direction', 'tg_to_wa')->first();

        $this->accountBotReaction(111111, 'AliceAssistantBot', (int) $reply->source_message_id, [['type' => 'emoji', 'emoji' => '❤']])->assertOk();

        $this->assertSame([['to' => '201000000001', 'id' => $reply->provider_message_id, 'emoji' => '❤', 'fromMe' => true]], $this->baileysReactions());
    }

    public function test_messages_from_unlinked_bots_are_ignored(): void
    {
        $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $this->accountBotReply(999999, 'RandomBot', ['text' => 'spam'])->assertOk();
        $this->assertSame([], $this->whatsappSends());
    }

    /* ---------------------- linking the user's own account ---------------------- */

    public function test_a_user_links_their_telegram_account_with_a_qr_code(): void
    {
        $user = $this->verifiedUser(withAccount: false);
        $this->actingAs($user);
        $this->postJson('/api/telegram/account/login/qr')->assertStatus(422)->assertJsonValidationErrors('consent');

        $qr = $this->postJson('/api/telegram/account/login/qr', ['consent' => true])->assertOk()->json('account');
        $id = $user->fresh()->telegramAccount->id;
        $this->assertSame(['pending', 'qr', "tg://login?token=QRTOKEN{$id}"], [$qr['status'], $qr['step'], $qr['qr_url']]);

        // The user scans it in Telegram → Settings → Devices: the next poll stores the session.
        $this->accountStates[$id] = ['connection' => 'open', 'session' => 'SECRET-SESSION', 'me' => ['id' => '7123', 'username' => 'alice', 'name' => 'Alice']];
        $res = $this->getJson('/api/telegram/account')->assertOk();
        $this->assertSame(['active', 'alice'], [$res->json('account.status'), $res->json('account.username')]);

        $account = $user->fresh()->telegramAccount;
        $this->assertSame(['SECRET-SESSION', 7123], [$account->session, $account->tg_user_id]);
        $this->assertNotSame('SECRET-SESSION', \Illuminate\Support\Facades\DB::table('telegram_accounts')->value('session')); // encrypted at rest
        $this->assertStringNotContainsString('SECRET-SESSION', $res->getContent());
        $this->assertStringNotContainsString('SECRET-SESSION', $this->getJson('/api/bridge')->getContent());
        $this->assertStringNotContainsString('SECRET-SESSION', json_encode($account->toArray()));
    }

    public function test_a_user_links_their_account_with_phone_code_and_two_step_password(): void
    {
        $user = $this->verifiedUser(withAccount: false);
        $this->actingAs($user);
        $this->postJson('/api/telegram/account/login/code', ['code' => '12345'])->assertStatus(422); // nothing started

        $this->postJson('/api/telegram/account/login/start', ['phone' => '+201001234567', 'consent' => true])->assertOk()
            ->assertJsonPath('account.step', 'code_sent');
        $this->providerOverrides['baileys'] = fn ($r) => str_ends_with($r->url(), '/login/code')
            ? \Illuminate\Support\Facades\Http::response(['ok' => true, 'password_needed' => true, 'connection' => 'password_needed', 'hint' => 'pet']) : null;
        $this->postJson('/api/telegram/account/login/code', ['code' => '12345'])->assertOk()
            ->assertJsonPath('account.step', 'password_needed')->assertJsonPath('account.password_hint', 'pet');
        $this->providerOverrides = [];
        $this->postJson('/api/telegram/account/login/password', ['password' => 'hunter2'])->assertOk()->assertJsonPath('account.status', 'active');

        $this->assertNotNull($user->fresh()->telegramAccount->consented_at);
        $this->assertDatabaseMissing('audit_logs', ['meta' => json_encode(['password' => 'hunter2'])]);
    }

    public function test_bots_cannot_be_linked_before_the_telegram_account(): void
    {
        $this->botDirectory['helperbot'] = 818181;
        $user = $this->verifiedUser(withAccount: false);
        $this->actingAs($user)->postJson('/api/telegram/bots', ['username' => 'HelperBot', 'platform' => 'telegram'])
            ->assertStatus(422)->assertJsonValidationErrors('username');
    }


    public function test_replies_for_an_unknown_or_inactive_account_are_ignored(): void
    {
        $alice = $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $this->accountBotReply(111111, 'AliceAssistantBot', ['text' => 'x'], null, 999)->assertOk();
        $alice['account']->update(['status' => 'revoked']);
        $this->accountBotReply(111111, 'AliceAssistantBot', ['text' => 'y'], null, $alice['account']->id)->assertOk();
        $this->assertSame([], $this->whatsappSends());
    }

    /* --------------------------- revocation and removal --------------------------- */

    public function test_a_session_ended_from_telegram_pauses_the_bridge_and_notifies_the_user(): void
    {
        $alice = $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $body = json_encode(['account_id' => $alice['account']->id, 'event' => 'revoked', 'reason' => 'AUTH_KEY_UNREGISTERED']);
        $this->call('POST', '/webhooks/telegram-user', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_BRIDGE_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, self::BAILEYS_SECRET),
        ], $body)->assertOk();

        $this->assertSame(['revoked', null], [$alice['account']->fresh()->status, $alice['account']->fresh()->session]);
        $this->assertSame('paused', $alice['conn']->fresh()->status->value);
        $this->assertStringContainsString('Telegram', $this->whatsappSends()[0]['text']['body']);

        // Linking again resumes the paused bridge.
        $this->actingAs($alice['user'])->postJson('/api/telegram/account/login/start', ['phone' => '+201001234567', 'consent' => true])->assertOk();
        $this->postJson('/api/telegram/account/login/code', ['code' => '11111'])->assertOk()->assertJsonPath('account.status', 'active');
        $this->assertSame('active', $alice['conn']->fresh()->status->value);
    }

    public function test_unlinking_logs_out_and_closes_the_bridge(): void
    {
        $alice = $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $this->actingAs($alice['user'])->deleteJson('/api/telegram/account')->assertOk();

        $this->assertCount(1, $this->accountControlCalls('logout'));
        $this->assertNull($alice['user']->fresh()->telegramAccount);
        $this->assertSame(['disconnected', 'revoked'], [$alice['conn']->fresh()->status->value, $alice['bot']->fresh()->status->value]);
    }

    public function test_deleting_the_bridge_account_logs_the_telegram_session_out_first(): void
    {
        $alice = $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $this->actingAs($alice['user'])->deleteJson('/api/account', ['password' => 'password'])->assertOk();
        $this->assertCount(1, $this->accountControlCalls('logout'));
        $this->assertSame(0, \App\Models\TelegramAccount::query()->count());
    }

    public function test_a_restarted_service_gets_the_sessions_back(): void
    {
        $alice = $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $this->artisan('bridge:telegram-reconnect')->assertSuccessful();
        $call = $this->accountControlCalls('connect')[0];
        $this->assertSame(['SESSION-'.$alice['user']->id, ['111111']], [$call['data']['session'], $call['data']['allowed_bot_ids']]);
    }

    public function test_a_send_to_an_account_the_service_forgot_reconnects_and_retries(): void
    {
        $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
        $forgotten = true;
        $this->providerOverrides['baileys'] = function ($r) use (&$forgotten) {
            if (str_ends_with($r->url(), '/send') && $forgotten) {
                return \Illuminate\Support\Facades\Http::response(['error' => ['code' => 'unknown_account', 'message' => 'Unknown account']], 404);
            }
            if (str_ends_with($r->url(), '/connect')) {
                $forgotten = false;
            }

            return null;
        };
        $this->postWhatsApp([$this->waMessage('201000000001', 'still there?', 'wamid.R1')])->assertOk();
        $this->assertCount(1, $this->accountControlCalls('connect'));
        $this->assertSame('sent', MessageEvent::query()->value('status')->value);
    }

    /* ------------------------- picking Telegram or Slack ------------------------- */

    public function test_the_dashboard_offers_both_destinations_and_quick_bots(): void
    {
        $user = $this->verifiedUser();
        $state = $this->actingAs($user)->getJson('/api/bridge')->assertOk();
        $this->assertSame(['telegram', 'slack'], $state->json('destinations'));
        $this->assertSame('account', $state->json('telegram_mode'));
        $this->assertSame([], $state->json('quick_bots.telegram'));
        $this->assertSame([], $state->json('quick_bots.slack'));
        $this->assertSame('active', $state->json('telegram_account.status'));
    }

    public function test_a_disabled_destination_cannot_be_picked(): void
    {
        config(['bridge.destinations' => ['telegram']]);
        $user = $this->verifiedUser();
        $this->actingAs($user)->postJson('/api/telegram/bots', ['username' => 'HelperBot', 'platform' => 'slack'])
            ->assertStatus(422)->assertJsonValidationErrors('platform');
    }
}
