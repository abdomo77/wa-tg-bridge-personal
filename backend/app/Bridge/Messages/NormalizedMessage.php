<?php

namespace App\Bridge\Messages;

use App\Enums\MessageType;

/**
 * Provider-neutral representation of one message. Serializable (plain arrays) so it can travel in queued jobs.
 */
final class NormalizedMessage
{
    public function __construct(
        public readonly MessageType $type,
        public readonly ?string $text = null,       // body for text, caption for media
        public readonly ?string $mediaId = null,    // provider media/file id at the SOURCE provider
        public readonly ?string $mime = null,
        public readonly ?string $filename = null,
        public readonly ?int $size = null,
        public readonly ?array $location = null,    // [lat, lng, name, address]
        public readonly ?string $replyToSourceId = null, // source provider message id being quoted
        public readonly ?string $fallbackText = null,    // used when the target cannot render the type
        public readonly array $flags = [],          // e.g. ['animated' => true]
    ) {}

    public function toArray(): array
    {
        return [
            'type' => $this->type->value,
            'text' => $this->text,
            'media_id' => $this->mediaId,
            'mime' => $this->mime,
            'filename' => $this->filename,
            'size' => $this->size,
            'location' => $this->location,
            'reply_to' => $this->replyToSourceId,
            'fallback' => $this->fallbackText,
            'flags' => $this->flags,
        ];
    }

    public static function fromArray(array $a): self
    {
        return new self(
            MessageType::from($a['type']), $a['text'] ?? null, $a['media_id'] ?? null, $a['mime'] ?? null,
            $a['filename'] ?? null, $a['size'] ?? null, $a['location'] ?? null, $a['reply_to'] ?? null,
            $a['fallback'] ?? null, $a['flags'] ?? [],
        );
    }

    /** Content kept in logs only when the user opted in. Never includes media bytes. */
    public function loggableContent(): array
    {
        return array_filter([
            'text' => $this->text,
            'filename' => $this->filename,
            'location' => $this->location,
            'fallback' => $this->fallbackText,
        ], fn ($v) => $v !== null);
    }

    /** Text description of the message, used when the destination can't accept the real type. */
    public function describe(): string
    {
        $label = match ($this->type) {
            MessageType::Location => '📍 Location: '.($this->location ? "https://maps.google.com/?q={$this->location[0]},{$this->location[1]}" : ''),
            MessageType::Sticker => '[Sticker'.($this->fallbackText ? ' '.$this->fallbackText : '').']',
            MessageType::Unsupported => $this->fallbackText ?? '[Unsupported message]',
            MessageType::Text => '',
            default => '['.ucfirst($this->type->value).($this->filename ? ": {$this->filename}" : '').']',
        };

        return trim($label.($this->text ? "\n".$this->text : ''));
    }
}
