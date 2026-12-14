<?php

namespace App\Bridge\Messages;

use App\Enums\MessageType;

class WhatsAppNormalizer
{
    /** @param array $m one element of value.messages[] from a Meta webhook */
    public function normalize(array $m): NormalizedMessage
    {
        $type = $m['type'] ?? 'unsupported';
        $reply = $m['context']['id'] ?? null;

        return match ($type) {
            'text' => new NormalizedMessage(MessageType::Text, $m['text']['body'] ?? '', replyToSourceId: $reply),
            'image', 'video', 'document' => new NormalizedMessage(
                MessageType::from($type),
                $m[$type]['caption'] ?? null,
                $m[$type]['id'] ?? null,
                $m[$type]['mime_type'] ?? null,
                $m[$type]['filename'] ?? null,
                replyToSourceId: $reply,
            ),
            'audio' => new NormalizedMessage(
                ($m['audio']['voice'] ?? false) ? MessageType::Voice : MessageType::Audio,
                null, $m['audio']['id'] ?? null, $m['audio']['mime_type'] ?? null, replyToSourceId: $reply,
            ),
            'sticker' => new NormalizedMessage(
                MessageType::Sticker, null, $m['sticker']['id'] ?? null, $m['sticker']['mime_type'] ?? 'image/webp',
                replyToSourceId: $reply, flags: ['animated' => (bool) ($m['sticker']['animated'] ?? false)],
            ),
            'location' => new NormalizedMessage(MessageType::Location, location: [
                (float) $m['location']['latitude'], (float) $m['location']['longitude'],
                $m['location']['name'] ?? null, $m['location']['address'] ?? null,
            ], replyToSourceId: $reply),
            'contacts' => $this->textFallback($this->contacts($m['contacts'] ?? []), $reply),
            'reaction' => $this->textFallback('[Reaction] '.($m['reaction']['emoji'] ?? '(removed)'), $m['reaction']['message_id'] ?? null),
            'interactive' => $this->textFallback(
                $m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? '[Interactive reply]', $reply),
            'button' => $this->textFallback($m['button']['text'] ?? '[Button]', $reply),
            default => new NormalizedMessage(MessageType::Unsupported, fallbackText: "[Unsupported WhatsApp message type: {$type}]", replyToSourceId: $reply),
        };
    }

    private function textFallback(string $text, ?string $reply): NormalizedMessage
    {
        return new NormalizedMessage(MessageType::Text, $text, replyToSourceId: $reply);
    }

    private function contacts(array $contacts): string
    {
        $lines = ['[Contact]'];
        foreach ($contacts as $c) {
            $phones = implode(', ', array_column($c['phones'] ?? [], 'phone'));
            $lines[] = trim(($c['name']['formatted_name'] ?? 'Unknown').' '.$phones);
        }

        return implode("\n", $lines);
    }
}
