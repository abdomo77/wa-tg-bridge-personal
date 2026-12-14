<?php

namespace Tests\Feature\Bridge;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Jobs\ForwardToTelegram;
use App\Jobs\ForwardToWhatsApp;
use App\Models\MessageEvent;
use App\Models\MessageMapping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeProviders;
use Tests\TestCase;

/**
 * Providers are MOCKED at the HTTP layer (see FakeProviders).
 */
class BidirectionalRoutingTest extends TestCase
{
    use FakeProviders, RefreshDatabase;

    private array $alice;


    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeProviders();
        $this->alice = $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
    }

    public function test_multiple_replies_to_one_message_are_all_delivered_in_order(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', 'tell me three things')]);
        foreach (['one', 'two', 'three'] as $t) {
            $this->botReply(111111, 'AliceAssistantBot', ['text' => $t]);
        }

        $bodies = array_map(fn ($m) => $m['text']['body'], $this->whatsappSends());
        $this->assertSame(['one', 'two', 'three'], $bodies);
    }

    public function test_duplicate_webhook_events_are_processed_once(): void
    {
        $msg = $this->waMessage('201000000001', 'only once', 'wamid.DUPLICATE1');
        $this->postWhatsApp([$msg])->assertOk();
        $this->postWhatsApp([$msg])->assertOk();
        $this->postWhatsApp([$msg, $msg])->assertOk();

        $this->assertCount(1, $this->telegramSends());

        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'r'], 777)->assertOk();
        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'r'], 777)->assertOk();
        $this->assertCount(1, $this->whatsappSends());
    }

    public function test_quoted_messages_are_mapped_in_both_directions(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', 'original', 'wamid.ORIG')]);
        $tgId = MessageMapping::query()->where('wa_message_id', 'wamid.ORIG')->value('tg_message_id');
        $this->assertNotNull($tgId);

        // Bot quotes the forwarded message -> WhatsApp reply must carry context to the original wamid.
        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'quoted answer', 'reply_to_message' => ['message_id' => $tgId]]);
        $this->assertSame('wamid.ORIG', $this->whatsappSends()[0]['context']['message_id']);

        // User quotes the bot answer on WhatsApp -> Telegram reply_parameters must point at the bot message.
        $answerWamid = MessageEvent::query()->where('direction', 'tg_to_wa')->value('provider_message_id');
        $answerTgId = (int) MessageEvent::query()->where('direction', 'tg_to_wa')->value('source_message_id');
        $this->postWhatsApp([$this->waMessage('201000000001', 'follow-up', null, ['context' => ['id' => $answerWamid]])]);
        $last = collect($this->telegramSends())->last();
        $this->assertSame($answerTgId, json_decode($last[2]['reply_parameters'], true)['message_id']);
    }

    public function test_unknown_whatsapp_sender_is_never_forwarded(): void
    {
        $this->postWhatsApp([$this->waMessage('209999999999', 'who am i')])->assertOk();

        $this->assertCount(0, $this->telegramSends());
        $wa = $this->whatsappSends();
        $this->assertCount(0, $wa);
        $this->assertSame(0, MessageEvent::query()->count());
    }

    public function test_messages_from_unverified_or_unknown_bots_are_ignored(): void
    {
        $this->botReply(333333, 'StrangerBot', ['text' => 'let me in'])->assertOk();
        // A bot that impersonates a connected bot's *username* but has a different immutable id.
        $this->botReply(444444, 'AliceAssistantBot', ['text' => 'spoofed'])->assertOk();
        // A human (not a bot) writing to the bridge bot.
        $this->postJson('/webhooks/telegram', ['update_id' => 1, 'message' => [
            'message_id' => 1, 'from' => ['id' => 5, 'is_bot' => false, 'first_name' => 'x'],
            'chat' => ['id' => 5, 'type' => 'private'], 'date' => now()->timestamp, 'text' => 'hi',
        ]], ['X-Telegram-Bot-Api-Secret-Token' => self::TG_SECRET])->assertOk();

        $this->assertCount(0, $this->whatsappSends());
    }

    public function test_message_content_does_not_decide_routing(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', '@OtherBot please answer')]);
        $this->assertSame('111111', $this->telegramSends()[0][1]);
    }

    public function test_delayed_bot_responses_within_the_service_window_are_delivered(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', 'slow question')]);
        $this->travel(5)->hours();
        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'slow answer']);

        $this->assertSame('slow answer', $this->whatsappSends()[0]['text']['body']);
    }

    public function test_expired_whatsapp_window_holds_replies_until_user_writes_again(): void
    {
        config(['bridge.whatsapp.reengage_template' => 'new_replies_waiting']);
        $this->postWhatsApp([$this->waMessage('201000000001', 'question')]);
        $this->travel(25)->hours();

        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'late answer']);
        $event = MessageEvent::query()->where('direction', 'tg_to_wa')->first();
        $this->assertSame(MessageStatus::Held, $event->status);
        // Only the approved template may be sent outside the window.
        $wa = $this->whatsappSends();
        $this->assertCount(1, $wa);
        $this->assertSame('template', $wa[0]['type']);

        // The user writes again: window reopens and the held reply is delivered.
        $this->postWhatsApp([$this->waMessage('201000000001', 'I am back')]);
        $this->assertSame(MessageStatus::Sent, $event->fresh()->status);
        $this->assertSame('late answer', collect($this->whatsappSends())->firstWhere('type', 'text')['text']['body']);
    }

    public function test_disconnecting_while_a_job_is_queued_drops_the_stale_message(): void
    {
        $conn = $this->alice['conn'];
        $event = MessageEvent::query()->create([
            'correlation_id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $this->alice['user']->id,
            'bridge_connection_id' => $conn->id, 'connection_version' => $conn->version,
            'direction' => 'tg_to_wa', 'type' => 'text', 'status' => 'queued', 'source_message_id' => '1',
        ]);
        $staleVersion = $conn->version;

        // The bot is disconnected (version bumps) before the worker picks the job up.
        app(\App\Bridge\Services\ConnectionManager::class)->disconnect($conn);
        ForwardToWhatsApp::dispatch($event->id, $conn->id, $staleVersion, ['type' => 'text', 'text' => 'stale reply']);

        $this->assertSame(MessageStatus::Dropped, $event->fresh()->status);
        $this->assertSame('connection_changed', $event->fresh()->error_code);
        $this->assertCount(0, $this->whatsappSends());
    }

    public function test_changing_the_bot_prevents_old_bot_from_reaching_the_user(): void
    {
        $user = $this->alice['user'];
        $newBot = \App\Models\TelegramBot::query()->create([
            'user_id' => $user->id, 'username' => 'AliceNewBot', 'telegram_id' => 555555, 'status' => 'verified',
            'verified_at' => now(), 'test_passed_at' => now(),
        ]);
        $this->botDirectory['alicenewbot'] = 555555;
        app(\App\Bridge\Services\ConnectionManager::class)->activate($user, $newBot);

        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'old bot still talking']);
        $this->assertCount(0, $this->whatsappSends());

        $this->postWhatsApp([$this->waMessage('201000000001', 'to the new bot')]);
        $this->assertSame('555555', $this->telegramSends()[0][1]);
    }

    public function test_paused_connection_does_not_forward(): void
    {
        app(\App\Bridge\Services\ConnectionManager::class)->pause($this->alice['conn']);
        $this->postWhatsApp([$this->waMessage('201000000001', 'paused?')]);
        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'paused reply']);

        $this->assertCount(0, $this->telegramSends());
        // Only the "forwarding is paused" notice goes back to the user.
        $this->assertCount(1, $this->whatsappSends());
        $this->assertNotSame('paused reply', $this->whatsappSends()[0]['text']['body']);
    }
}
