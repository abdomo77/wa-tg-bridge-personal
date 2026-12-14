<?php

namespace App\Jobs;

use App\Bridge\Contracts\WhatsAppGateway;
use App\Bridge\Messages\NormalizedMessage;
use App\Bridge\Support\AudioTranscoder;
use App\Bridge\Support\Destinations;
use App\Bridge\Support\DownloadedFile;
use App\Bridge\Support\ProviderException;
use App\Enums\MessageType;
use App\Models\BridgeConnection;
use App\Models\MediaAttachment;
use App\Models\MessageEvent;
use App\Models\MessageMapping;

class ForwardToWhatsApp extends ForwardJob
{
    /** WhatsApp Cloud API media limits (bytes). */
    private const LIMITS = [
        'image' => 5 * 1024 * 1024, 'video' => 16 * 1024 * 1024, 'audio' => 16 * 1024 * 1024,
        'sticker' => 500 * 1024, 'document' => 100 * 1024 * 1024,
    ];

    private const AUDIO_MIMES = ['audio/aac', 'audio/amr', 'audio/mpeg', 'audio/mp4', 'audio/ogg'];

    protected function provider(): string
    {
        return 'whatsapp';
    }

    protected function deliver(MessageEvent $event, BridgeConnection $conn, NormalizedMessage $m): ?string
    {
        $identity = $conn->whatsappIdentity;
        if (! $identity?->isVerified()) {
            throw new ProviderException('whatsapp', 'WhatsApp identity not verified', 'identity_unverified');
        }
        if (! $identity->serviceWindowOpen()) {
            throw new ProviderException('whatsapp', 'Customer service window closed', 'window_expired');
        }
        $wa = app(WhatsAppGateway::class);
        $to = $identity->wa_id;

        $context = null;
        if ($m->replyToSourceId) {
            $context = MessageMapping::query()->where('conversation_id', $event->conversation_id)
                ->where('tg_message_id', (int) $m->replyToSourceId)->value('wa_message_id');
        }

        $wamid = match (true) {
            $m->type === MessageType::Text => $wa->sendText($to, (string) $m->text, $context),
            $m->type === MessageType::Location => $wa->sendLocation($to, $m->location[0], $m->location[1], $m->location[2] ?? null, $m->location[3] ?? null, $context),
            $m->type === MessageType::Sticker && ($m->flags['animated'] ?? false) => $wa->sendText($to, $m->describe(), $context),
            $m->type->isMedia() && $m->mediaId !== null => $this->sendMedia($wa, $to, $event, $m, $context),
            default => $wa->sendText($to, $m->describe() ?: '[Empty message]', $context),
        };

        MessageMapping::query()->create([
            'user_id' => $event->user_id,
            'conversation_id' => $event->conversation_id,
            'message_event_id' => $event->id,
            'connection_version' => $this->connectionVersion,
            'wa_message_id' => $wamid,
            'tg_message_id' => (int) $event->source_message_id,
            'tg_chat_id' => (int) $conn->telegramBot->telegram_id,
        ]);
        $event->conversation?->forceFill(['last_outbound_at' => now()])->save();

        return $wamid;
    }

    /** Formats WhatsApp plays as audio as they are: Ogg only with the Opus codec. */
    private function playableAudio(string $mime, DownloadedFile $file): bool
    {
        return in_array($mime, self::AUDIO_MIMES, true) && ($mime !== 'audio/ogg' || AudioTranscoder::isOggOpus($file));
    }

    private function sendMedia(WhatsAppGateway $wa, string $to, MessageEvent $event, NormalizedMessage $m, ?string $context): string
    {
        try {
            $file = Destinations::gateway($event->connection->telegramBot)->downloadFile($m->mediaId);
        } catch (ProviderException $e) {
            if ($e->errorCode === 'media_too_large') {
                return $wa->sendText($to, $m->describe()."\n(media too large to forward)", $context);
            }
            throw $e;
        }
        $mime = strtok((string) ($m->mime ?? $file->mime ?? 'application/octet-stream'), ';');
        $file = new DownloadedFile($file->disk, $file->path, $mime, $file->size, $m->filename ?? $file->filename);
        MediaAttachment::query()->create([
            'user_id' => $event->user_id, 'message_event_id' => $event->id, 'kind' => $m->type->value,
            'mime_type' => $mime, 'size_bytes' => $file->size, 'disk' => $file->disk, 'path' => null, 'purged_at' => now(),
        ]);

        try {
            // e.g. Ogg Vorbis from a Slack agent: convert to Ogg Opus so it arrives as a playable voice note.
            if (in_array($m->type, [MessageType::Voice, MessageType::Audio], true) && ! $this->playableAudio($mime, $file)
                && ($converted = app(AudioTranscoder::class)->toOggOpus($file))) {
                $file->delete();
                [$file, $mime] = [$converted, 'audio/ogg'];
            }
            $type = match ($m->type) {
                MessageType::Image => 'image',
                MessageType::Video => 'video',
                // Audio that could not be converted (no ffmpeg, broken file) still arrives, as a file.
                MessageType::Voice, MessageType::Audio => $this->playableAudio($mime, $file) ? 'audio' : 'document',
                MessageType::Sticker => 'sticker',
                default => 'document',
            };
            if ($file->size > self::LIMITS[$type]) {
                $type = $file->size <= self::LIMITS['document'] && $type !== 'sticker' ? 'document' : null;
            }
            if ($type === null) {
                return $wa->sendText($to, $m->describe()."\n(media too large for WhatsApp)", $context);
            }
            $mediaId = $wa->uploadMedia($file, $mime);
            $captionable = in_array($type, ['image', 'video', 'document'], true);
            $wamid = $wa->sendMedia($to, $type, $mediaId, $captionable ? $m->text : null, $type === 'document' ? ($m->filename ?? $file->filename) : null, $context);
            if (! $captionable && $m->text) {
                $wa->sendText($to, $m->text, $context); // audio/sticker can't carry captions: send separately
            }

            return $wamid;
        } catch (ProviderException $e) {
            if ($m->type === MessageType::Sticker && ! $e->retryable) {
                return $wa->sendText($to, $m->describe(), $context); // e.g. sticker dimensions rejected
            }
            throw $e;
        } finally {
            $file->delete();
        }
    }
}
