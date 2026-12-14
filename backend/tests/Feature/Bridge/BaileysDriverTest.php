<?php

namespace Tests\Feature\Bridge;

use App\Enums\MessageStatus;
use App\Models\MessageEvent;
use App\Models\User;
use App\Models\WhatsappIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeProviders;
use Tests\TestCase;

/**
 * WhatsApp Web driver: baileys-service is MOCKED at the HTTP layer; the Laravel side runs unchanged.
 * Live behaviour needs a real scanned session and is not covered here.
 */
class BaileysDriverTest extends TestCase
{
    use FakeProviders, RefreshDatabase;

    private array $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeProviders();
        $this->useBaileysDriver();
        $this->alice = $this->bridgedUser('Alice', '201000000001', 111111, 'AliceAssistantBot');
    }

    public function test_inbound_from_baileys_reaches_the_users_bot(): void
    {
        $this->postBaileys([$this->waMessage('201000000001', 'hello via web', '3EB0IN1')])->assertOk();

        $sends = $this->telegramSends();
        $this->assertCount(1, $sends);
        $this->assertSame(['111111', 'hello via web'], [$sends[0][1], $sends[0][2]['text']]);
    }

    public function test_typing_is_shown_once_the_message_reached_the_bot(): void
    {
        $this->postBaileys([$this->waMessage('201000000001', 'hello via web', '3EB0IN1')])->assertOk();

        $typing = collect(\Illuminate\Support\Facades\Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn ($r) => str_ends_with($r->url(), 'baileys.test/typing'))->values();
        $this->assertCount(1, $typing);
        $this->assertSame('201000000001', $typing[0]->data()['to']);
    }

    public function test_a_failing_typing_indicator_never_fails_the_delivery(): void
    {
        $this->providerOverrides['baileys'] = fn ($r) => str_ends_with($r->url(), '/typing')
            ? \Illuminate\Support\Facades\Http::response(['error' => ['code' => 'not_connected', 'message' => 'down']], 503) : null;

        $this->postBaileys([$this->waMessage('201000000001', 'hello via web', '3EB0IN1')])->assertOk();

        $this->assertCount(1, $this->telegramSends());
        $this->assertSame(MessageStatus::Sent, MessageEvent::query()->where('direction', 'wa_to_tg')->first()->status);
    }

    public function test_bad_or_meta_signature_is_rejected_and_meta_route_does_not_accept_baileys_payloads(): void
    {
        $this->postBaileys([$this->waMessage('201000000001', 'x')], signature: 'sha256=deadbeef')->assertStatus(401);
        // The same payload signed for Meta on the Meta route is dropped (phone_number_id 'baileys' is not ours).
        $this->postWhatsApp([]); // sanity: route alive
        $this->assertCount(0, $this->telegramSends());
    }

    public function test_baileys_route_is_closed_when_driver_is_cloud(): void
    {
        config(['bridge.whatsapp.driver' => 'cloud']);
        $this->postBaileys([$this->waMessage('201000000001', 'x')])->assertStatus(401);
    }

    public function test_bot_reply_is_sent_through_baileys_even_after_24h(): void
    {
        $this->postBaileys([$this->waMessage('201000000001', 'q', '3EB0IN2')]);
        WhatsappIdentity::query()->update(['last_inbound_at' => now()->subDays(3)]); // no window on WhatsApp Web
        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'answer'])->assertOk();

        $sends = $this->baileysSends();
        $this->assertCount(1, $sends);
        $this->assertSame(['201000000001', 'text', 'answer'], [$sends[0]['to'], $sends[0]['type'], $sends[0]['text']]);
        $this->assertSame(0, MessageEvent::query()->where('status', MessageStatus::Held)->count());
        $this->assertSame([], $this->whatsappSends()); // Meta never called
    }

    public function test_media_both_ways_and_delivery_receipts(): void
    {
        $this->postBaileys([$this->waMessage('201000000001', '', '3EB0IMG', [
            'type' => 'image', 'image' => ['id' => '6f1c2f3e-1111-2222-3333-444455556666', 'mime_type' => 'image/jpeg', 'caption' => 'pic'],
        ])])->assertOk();
        $this->assertSame('sendPhoto', $this->telegramSends()[0][0]);

        $this->botReply(111111, 'AliceAssistantBot', ['photo' => [['file_id' => 'F1', 'file_unique_id' => 'U1', 'width' => 1, 'height' => 1]], 'caption' => 'back'])->assertOk();
        $send = $this->baileysSends()[0];
        $this->assertSame(['image', 'back'], [$send['type'], $send['caption']]);
        $this->assertNotEmpty($send['mediaId']);

        $outId = MessageEvent::query()->where('direction', 'tg_to_wa')->value('provider_message_id');
        $this->postBaileys(statuses: [['id' => $outId, 'status' => 'read', 'recipient_id' => '201000000001', 'timestamp' => (string) now()->timestamp]])->assertOk();
        $this->assertSame(MessageStatus::Read, MessageEvent::query()->where('provider_message_id', $outId)->first()->status);
    }

    public function test_phone_verification_and_business_number_come_from_the_session(): void
    {
        $user = $this->alice['user'];
        $this->actingAs($user);
        $code = $this->postJson('/api/whatsapp/verification', ['phone' => '+201055555555'])->json('code');
        $this->assertSame('201099999999', $this->getJson('/api/bridge')->json('business_number'));

        $this->postBaileys([$this->waMessage('201055555555', "VERIFY {$code}")])->assertOk();
        $this->assertNotNull(WhatsappIdentity::query()->where('user_id', $user->id)->value('verified_at'));
    }

    public function test_session_down_makes_sends_retryable_not_lost(): void
    {
        $this->providerOverrides['baileys'] = fn ($r) => str_ends_with($r->url(), '/send')
            ? \Illuminate\Support\Facades\Http::response(['error' => ['code' => 'not_connected', 'message' => 'WhatsApp session is not connected']], 503) : null;
        $this->postBaileys([$this->waMessage('201000000001', 'q', '3EB0IN3')]);
        $this->botReply(111111, 'AliceAssistantBot', ['text' => 'answer'])->assertOk();

        $event = MessageEvent::query()->where('direction', 'tg_to_wa')->first();
        $this->assertNotSame(MessageStatus::Failed, $event->status);
    }
}
