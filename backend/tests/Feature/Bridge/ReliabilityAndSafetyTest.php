<?php

namespace Tests\Feature\Bridge;

use App\Enums\MessageStatus;
use App\Models\MessageEvent;
use App\Models\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeProviders;
use Tests\TestCase;

class ReliabilityAndSafetyTest extends TestCase
{
    use FakeProviders, RefreshDatabase;

    private array $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeProviders();
        $this->alice = $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
    }

    /* ---------------- webhook authentication ---------------- */

    public function test_whatsapp_webhook_rejects_invalid_signature(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', 'x')], [], 'sha256=deadbeef')->assertStatus(401);
        $this->assertCount(0, $this->telegramSends());
    }

    public function test_whatsapp_webhook_verification_handshake(): void
    {
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=12345')
            ->assertOk()->assertSee('12345');
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=12345')->assertForbidden();
    }

    public function test_telegram_webhook_rejects_wrong_secret(): void
    {
        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'x'], null, 'wrong-secret')->assertForbidden();
        $this->assertCount(0, $this->whatsappSends());
    }

    public function test_replayed_old_events_are_ignored(): void
    {
        $old = $this->waMessage('201000000001', 'old', null, ['timestamp' => (string) now()->subDays(5)->timestamp]);
        $this->postWhatsApp([$old])->assertOk();
        $this->assertCount(0, $this->telegramSends());
    }

    public function test_events_for_another_phone_number_id_are_ignored(): void
    {
        config(['bridge.whatsapp.phone_number_id' => 'some-other-number']);
        $this->postWhatsApp([$this->waMessage('201000000001', 'x')])->assertOk();
        $this->assertCount(0, $this->telegramSends());
    }

    /* ---------------- loop prevention ---------------- */

    public function test_bridge_bot_never_processes_its_own_messages(): void
    {
        $this->botReply(self::BRIDGE_BOT_ID, 'CentralBridgeBot', ['text' => 'echo'])->assertOk();
        $this->assertCount(0, $this->whatsappSends());
    }

    public function test_runaway_bot_is_cut_off_by_the_loop_guard(): void
    {
        config(['bridge.routing.max_replies_per_inbound' => 5]);
        $this->postWhatsApp([$this->waMessage('201000000001', 'start')]);
        for ($i = 0; $i < 12; $i++) {
            $this->botReply(111111, 'AliceAssistantBot', ['text' => "spam {$i}"]);
        }

        $this->assertCount(5, $this->whatsappSends());
        $this->assertSame(7, MessageEvent::query()->where('error_code', 'loop_guard')->count());

        // A new human message resets the counter.
        $this->postWhatsApp([$this->waMessage('201000000001', 'again')]);
        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'ok']);
        $this->assertCount(6, $this->whatsappSends());
    }

    public function test_bot_rate_limit_per_minute(): void
    {
        config(['bridge.routing.max_bot_messages_per_minute' => 3, 'bridge.routing.max_replies_per_inbound' => 100]);
        $this->postWhatsApp([$this->waMessage('201000000001', 'go')]);
        for ($i = 0; $i < 5; $i++) {
            $this->botReply(111111, 'AliceAssistantBot', ['text' => "m{$i}"]);
        }
        $this->assertCount(3, $this->whatsappSends());
        $this->assertSame(2, MessageEvent::query()->where('error_code', 'bot_rate_limited')->count());
    }


    public function test_per_user_rate_limit(): void
    {
        config(['bridge.routing.max_user_messages_per_minute' => 2]);
        foreach (range(1, 4) as $i) {
            $this->postWhatsApp([$this->waMessage('201000000001', "m{$i}")]);
        }
        $this->assertCount(2, $this->telegramSends());
        $this->assertSame(2, MessageEvent::query()->where('error_code', 'rate_limited')->count());
    }

    public function test_global_maintenance_mode_pauses_routing(): void
    {
        SystemSetting::put('bridge.paused', true);
        $this->postWhatsApp([$this->waMessage('201000000001', 'x')]);
        $this->assertCount(0, $this->telegramSends());
    }

    /* ---------------- provider failures ---------------- */

    public function test_transient_telegram_failure_is_retried_not_lost(): void
    {
        $this->providerOverrides['telegram'] = fn (Request $r) => str_contains($r->url(), 'sendMessage')
            ? Http::response(['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway'], 502) : null;

        $this->postWhatsApp([$this->waMessage('201000000001', 'will retry')]);
        $event = MessageEvent::query()->first();
        $this->assertSame(MessageStatus::Queued, $event->status); // released back to the queue
        $this->assertSame('provider_unavailable', $event->error_code);
        $this->assertDatabaseHas('delivery_attempts', ['message_event_id' => $event->id, 'outcome' => 'retry', 'http_status' => 502]);
    }

    public function test_permanent_telegram_failure_marks_failed_and_notifies_user(): void
    {
        $this->providerOverrides['telegram'] = fn (Request $r) => str_contains($r->url(), 'sendMessage')
            ? Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot-to-bot communication is disabled'], 403) : null;

        $this->postWhatsApp([$this->waMessage('201000000001', 'nope')]);
        $event = MessageEvent::query()->first();
        $this->assertSame(MessageStatus::Failed, $event->status);
        $this->assertSame('forbidden', $event->error_code);
        $this->assertSame('down', $this->alice['bot']->fresh()->health_status);
        $this->assertStringContainsString('@AliceAssistantBot', $this->whatsappSends()[0]['text']['body']);
    }

    public function test_circuit_breaker_opens_after_repeated_outages(): void
    {
        config(['bridge.routing.circuit_breaker.failure_threshold' => 3]);
        $this->providerOverrides['telegram'] = fn () => Http::response(['ok' => false, 'description' => 'down'], 503);
        foreach (range(1, 3) as $i) {
            $this->postWhatsApp([$this->waMessage('201000000001', "m{$i}")]);
        }
        $this->assertTrue(app(\App\Bridge\Services\CircuitBreaker::class)->isOpen('telegram'));

        // While open, new jobs don't hit the provider at all.
        $before = count($this->telegramSends());
        $this->postWhatsApp([$this->waMessage('201000000001', 'm4')]);
        $this->assertCount($before, $this->telegramSends());
    }

    public function test_whatsapp_delivery_statuses_are_tracked_monotonically(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', 'q')]);
        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'a']);
        $event = MessageEvent::query()->where('direction', 'tg_to_wa')->first();
        $wamid = $event->provider_message_id;

        $status = fn ($s) => ['id' => $wamid, 'status' => $s, 'timestamp' => (string) now()->timestamp, 'recipient_id' => '201000000001'];
        $this->postWhatsApp([], [$status('delivered')]);
        $this->postWhatsApp([], [$status('read')]);
        $this->postWhatsApp([], [$status('delivered')]); // duplicate/late: ignored by dedupe + monotonic rank

        $event->refresh();
        $this->assertSame(MessageStatus::Read, $event->status);
        $this->assertNotNull($event->delivered_at);
        $this->assertNotNull($event->read_at);
    }

    public function test_status_for_a_different_recipient_is_ignored(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', 'q')]);
        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'a']);
        $event = MessageEvent::query()->where('direction', 'tg_to_wa')->first();
        $this->postWhatsApp([], [['id' => $event->provider_message_id, 'status' => 'read', 'timestamp' => (string) now()->timestamp, 'recipient_id' => '209999']]);
        $this->assertSame(MessageStatus::Sent, $event->fresh()->status);
    }

    /* ---------------- media ---------------- */

    public function test_whatsapp_image_is_downloaded_and_uploaded_to_telegram(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', '', null, [
            'type' => 'image', 'image' => ['id' => 'MEDIA123', 'mime_type' => 'image/jpeg', 'caption' => 'look at this'],
        ])]);

        $send = $this->telegramSends()[0];
        $this->assertSame('sendPhoto', $send[0]);
        $this->assertSame('111111', $send[1]);
        $this->assertDatabaseHas('media_attachments', ['kind' => 'image', 'path' => null]); // temp file purged
        \Illuminate\Support\Facades\Storage::disk('local')->assertDirectoryEmpty('bridge-tmp');
    }

    public function test_whatsapp_voice_note_becomes_telegram_voice(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', '', null, [
            'type' => 'audio', 'audio' => ['id' => 'VOICE1', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true],
        ])]);
        $this->assertSame('sendVoice', $this->telegramSends()[0][0]);
    }

    public function test_whatsapp_location_becomes_telegram_venue(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', '', null, [
            'type' => 'location', 'location' => ['latitude' => 30.04, 'longitude' => 31.23, 'name' => 'Cairo Tower', 'address' => 'Zamalek'],
        ])]);
        $this->assertSame('sendVenue', $this->telegramSends()[0][0]);
    }

    public function test_telegram_photo_with_caption_reaches_whatsapp_as_image(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', 'send me a photo')]);
        $this->botReply(111111, 'AliceAssistantBot', [
            'photo' => [['file_id' => 'small', 'file_size' => 10], ['file_id' => 'large', 'file_size' => 11]],
            'caption' => 'here it is',
        ]);
        $wa = $this->whatsappSends()[0];
        $this->assertSame('image', $wa['type']);
        $this->assertSame('here it is', $wa['image']['caption']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'getFile') && $r['file_id'] === 'large');
    }

    public function test_animated_sticker_falls_back_to_text_instead_of_being_lost(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', 'sticker pls')]);
        $this->botReply(111111, 'AliceAssistantBot', ['sticker' => ['file_id' => 'stk', 'emoji' => '😀', 'is_animated' => true]]);
        $wa = $this->whatsappSends()[0];
        $this->assertSame('text', $wa['type']);
        $this->assertStringContainsString('😀', $wa['text']['body']);
    }

    public function test_unsupported_whatsapp_type_is_forwarded_as_meaningful_text(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', '', null, ['type' => 'order', 'order' => []])]);
        $this->assertStringContainsString('Unsupported WhatsApp message type: order', $this->telegramSends()[0][2]['text']);
    }

    /* ---------------- privacy ---------------- */

    public function test_message_content_is_not_stored_by_default(): void
    {
        $this->postWhatsApp([$this->waMessage('201000000001', 'secret text')]);
        $this->assertNull(MessageEvent::query()->first()->getRawOriginal('content'));
    }

    public function test_message_content_is_stored_encrypted_when_user_opts_in(): void
    {
        $this->alice['user']->update(['store_message_content' => true]);
        $this->postWhatsApp([$this->waMessage('201000000001', 'keep me')]);
        $event = MessageEvent::query()->first();
        $this->assertStringNotContainsString('keep me', (string) $event->getRawOriginal('content'));
        $this->assertSame('keep me', $event->content['text']);
    }

    /* ---------------- queue durability ---------------- */

    public function test_queued_messages_survive_a_worker_restart(): void
    {
        config(['queue.default' => 'database']);

        $this->postWhatsApp([$this->waMessage('201000000001', 'persisted')])->assertOk();
        // Webhook was ACKed; nothing delivered yet; the job is durably stored.
        $this->assertCount(0, $this->telegramSends());
        $this->assertSame(1, \DB::table('jobs')->count());

        // A fresh worker process picks the work up (process router job, then forward job).
        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true]);

        $this->assertCount(1, $this->telegramSends());
        $this->assertSame(0, \DB::table('jobs')->count());
        $this->assertSame(MessageStatus::Sent, MessageEvent::query()->first()->status);
    }
}
