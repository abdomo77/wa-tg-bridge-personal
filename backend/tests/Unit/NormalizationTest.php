<?php

namespace Tests\Unit;

use App\Bridge\Messages\TelegramFormatter;
use App\Bridge\Messages\TelegramNormalizer;
use App\Bridge\Messages\WhatsAppNormalizer;
use App\Bridge\Support\ProviderException;
use App\Enums\MessageType;
use PHPUnit\Framework\TestCase;

class NormalizationTest extends TestCase
{
    public function test_telegram_entities_become_whatsapp_formatting_with_utf16_offsets(): void
    {
        $f = new TelegramFormatter;
        // "😀 bold and code" — the emoji is 2 UTF-16 code units.
        $text = "😀 bold and code";
        $out = $f->toWhatsApp($text, [
            ['type' => 'bold', 'offset' => 3, 'length' => 4],
            ['type' => 'code', 'offset' => 12, 'length' => 4],
        ]);
        $this->assertSame('😀 *bold* and `code`', $out);
    }

    public function test_text_link_keeps_url(): void
    {
        $out = (new TelegramFormatter)->toWhatsApp('see docs', [['type' => 'text_link', 'offset' => 4, 'length' => 4, 'url' => 'https://x.y']]);
        $this->assertSame('see docs (https://x.y)', $out);
    }

    public function test_whatsapp_normalizer_types(): void
    {
        $n = new WhatsAppNormalizer;
        $this->assertSame(MessageType::Voice, $n->normalize(['type' => 'audio', 'audio' => ['id' => '1', 'voice' => true]])->type);
        $this->assertSame(MessageType::Audio, $n->normalize(['type' => 'audio', 'audio' => ['id' => '1']])->type);
        $doc = $n->normalize(['type' => 'document', 'document' => ['id' => '2', 'filename' => 'a.pdf', 'caption' => 'c'], 'context' => ['id' => 'wamid.Q']]);
        $this->assertSame(['a.pdf', 'c', 'wamid.Q'], [$doc->filename, $doc->text, $doc->replyToSourceId]);
        $this->assertStringContainsString('[Contact]', $n->normalize(['type' => 'contacts', 'contacts' => [['name' => ['formatted_name' => 'Sara'], 'phones' => [['phone' => '+1']]]]])->text);
        $this->assertSame(MessageType::Unsupported, $n->normalize(['type' => 'mystery'])->type);
    }

    public function test_telegram_normalizer_picks_largest_photo_and_handles_venue(): void
    {
        $n = new TelegramNormalizer;
        $m = $n->normalize(['message_id' => 1, 'photo' => [['file_id' => 's'], ['file_id' => 'L']], 'caption' => 'hi']);
        $this->assertSame(['L', 'hi', MessageType::Image], [$m->mediaId, $m->text, $m->type]);
        $v = $n->normalize(['venue' => ['location' => ['latitude' => 1, 'longitude' => 2], 'title' => 'T', 'address' => 'A']]);
        $this->assertSame([1.0, 2.0, 'T', 'A'], $v->location);
        $this->assertSame(MessageType::Video, $n->normalize(['animation' => ['file_id' => 'g']])->type);
    }

    public function test_provider_errors_are_classified(): void
    {
        $this->assertTrue(ProviderException::fromTelegram(429, ['description' => 'Too Many Requests', 'parameters' => ['retry_after' => 7]])->retryable);
        $this->assertSame(7, ProviderException::fromTelegram(429, ['parameters' => ['retry_after' => 7]])->retryAfter);
        $this->assertFalse(ProviderException::fromTelegram(403, ['description' => 'Forbidden'])->retryable);
        $this->assertSame('window_expired', ProviderException::fromWhatsApp(400, ['error' => ['code' => 131047]])->errorCode);
        $this->assertTrue(ProviderException::fromWhatsApp(400, ['error' => ['code' => 130429]])->retryable);
    }
}
