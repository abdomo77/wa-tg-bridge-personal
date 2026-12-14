<?php

namespace App\Bridge\Messages;

use App\Enums\MessageType;

class TelegramNormalizer
{
    public function __construct(private readonly TelegramFormatter $formatter = new TelegramFormatter) {}

    /** @param array $m Telegram Message object */
    public function normalize(array $m): NormalizedMessage
    {
        $reply = isset($m['reply_to_message']['message_id']) ? (string) $m['reply_to_message']['message_id'] : null;
        $caption = isset($m['caption']) ? $this->formatter->toWhatsApp($m['caption'], $m['caption_entities'] ?? []) : null;

        if (isset($m['text'])) {
            return new NormalizedMessage(MessageType::Text, $this->formatter->toWhatsApp($m['text'], $m['entities'] ?? []), replyToSourceId: $reply);
        }
        if (! empty($m['photo'])) {
            $p = end($m['photo']); // largest size

            return new NormalizedMessage(MessageType::Image, $caption, $p['file_id'], $p['mime_type'] ?? 'image/jpeg', size: $p['file_size'] ?? null, replyToSourceId: $reply);
        }
        foreach (['video' => MessageType::Video, 'animation' => MessageType::Video, 'video_note' => MessageType::Video,
            'voice' => MessageType::Voice, 'audio' => MessageType::Audio, 'document' => MessageType::Document] as $key => $type) {
            if (isset($m[$key])) {
                $f = $m[$key];

                return new NormalizedMessage($type, $caption, $f['file_id'], $f['mime_type'] ?? ($key === 'voice' ? 'audio/ogg' : ($type === MessageType::Video ? 'video/mp4' : null)),
                    $f['file_name'] ?? null, $f['file_size'] ?? null, replyToSourceId: $reply);
            }
        }
        if (isset($m['sticker'])) {
            $s = $m['sticker'];

            return new NormalizedMessage(MessageType::Sticker, null, $s['file_id'], 'image/webp', size: $s['file_size'] ?? null,
                replyToSourceId: $reply, fallbackText: $s['emoji'] ?? null,
                flags: ['animated' => (bool) (($s['is_animated'] ?? false) || ($s['is_video'] ?? false))]);
        }
        if (isset($m['venue'])) {
            $v = $m['venue'];

            return new NormalizedMessage(MessageType::Location, location: [(float) $v['location']['latitude'], (float) $v['location']['longitude'], $v['title'] ?? null, $v['address'] ?? null], replyToSourceId: $reply);
        }
        if (isset($m['location'])) {
            return new NormalizedMessage(MessageType::Location, location: [(float) $m['location']['latitude'], (float) $m['location']['longitude'], null, null], replyToSourceId: $reply);
        }
        if (isset($m['contact'])) {
            $c = $m['contact'];

            return new NormalizedMessage(MessageType::Text, trim("[Contact]\n".($c['first_name'] ?? '').' '.($c['last_name'] ?? '').' '.($c['phone_number'] ?? '')), replyToSourceId: $reply);
        }
        if (isset($m['poll'])) {
            $opts = implode("\n", array_map(fn ($o) => '• '.$o['text'], $m['poll']['options'] ?? []));

            return new NormalizedMessage(MessageType::Text, "📊 {$m['poll']['question']}\n{$opts}", replyToSourceId: $reply);
        }
        if (isset($m['dice'])) {
            return new NormalizedMessage(MessageType::Text, ($m['dice']['emoji'] ?? '🎲').' '.($m['dice']['value'] ?? ''), replyToSourceId: $reply);
        }

        return new NormalizedMessage(MessageType::Unsupported, fallbackText: '[Unsupported Telegram message type]', replyToSourceId: $reply);
    }
}
