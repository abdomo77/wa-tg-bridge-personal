<?php

namespace App\Jobs;

use App\Bridge\Contracts\TelegramGateway;
use App\Bridge\Contracts\WhatsAppGateway;
use App\Bridge\Messages\NormalizedMessage;
use App\Bridge\Services\ConnectionManager;
use App\Bridge\Services\SignalAccountManager;
use App\Bridge\Services\WhatsAppNotifier;
use App\Bridge\Support\Destinations;
use App\Bridge\Support\DownloadedFile;
use App\Bridge\Support\ProviderException;
use App\Enums\MessageType;
use App\Models\BridgeConnection;
use App\Models\MediaAttachment;
use App\Models\MessageEvent;
use App\Models\MessageMapping;

class ForwardToTelegram extends ForwardJob
{
    protected function provider(): string
    {
        return 'telegram';
    }

    protected function deliver(MessageEvent $event, BridgeConnection $conn, NormalizedMessage $m): ?string
    {
        $bot = $conn->telegramBot;
        $tg = Destinations::gateway($bot);
        $chatId = $bot->address();

        $replyTo = null;
        if ($m->replyToSourceId) {
            $replyTo = MessageMapping::query()->where('conversation_id', $event->conversation_id)
                ->where('wa_message_id', $m->replyToSourceId)->value('tg_message_id');
        }

        $sent = match (true) {
            $m->type === MessageType::Text => $tg->sendMessage($chatId, (string) $m->text, $replyTo),
            $m->type === MessageType::Location => $tg->sendLocation($chatId, $m->location[0], $m->location[1], $m->location[2] ?? null, $m->location[3] ?? null, $replyTo),
            $m->type->isMedia() && $m->mediaId !== null => $this->sendMedia($tg, $chatId, $event, $m, $replyTo),
            default => $tg->sendMessage($chatId, $m->describe() ?: '[Empty message]', $replyTo),
        };

        // A bot-to-bot private chat id equals the destination bot id; anything else means misrouting.
        if (isset($sent['chat']['id']) && (int) $sent['chat']['id'] !== (int) $bot->telegram_id) {
            // The @username now belongs to a different bot: stop routing until the user re-verifies.
            app(ConnectionManager::class)->pause($conn);
            $bot->update(['health_status' => 'down', 'last_error' => 'bot_identity_changed']);
            throw new ProviderException('telegram', 'Destination mismatch', 'destination_mismatch');
        }

        MessageMapping::query()->create([
            'user_id' => $event->user_id,
            'conversation_id' => $event->conversation_id,
            'message_event_id' => $event->id,
            'connection_version' => $this->connectionVersion,
            'wa_message_id' => (string) $event->source_message_id,
            'tg_message_id' => (int) $sent['message_id'],
            'tg_chat_id' => (int) ($sent['chat']['id'] ?? $bot->telegram_id),
        ]);

        $this->showTyping($conn);

        return (string) $sent['message_id'];
    }

    /** The message reached the bot: show "typing…" on WhatsApp until its reply comes back. Never fails the delivery. */
    private function showTyping(BridgeConnection $conn): void
    {
        $waId = $conn->whatsappIdentity?->wa_id;
        if (! $waId || ! config('bridge.whatsapp.typing_indicator', true)) {
            return;
        }
        try {
            app(WhatsAppGateway::class)->typing($waId);
        } catch (\Throwable $e) {
            logger()->info('WhatsApp typing indicator failed', ['error' => $e->getMessage()]);
        }
    }

    private function sendMedia(TelegramGateway $tg, int|string $chatId, MessageEvent $event, NormalizedMessage $m, ?int $replyTo): array
    {
        $wa = app(WhatsAppGateway::class);
        try {
            $file = $wa->downloadMedia($m->mediaId);
        } catch (ProviderException $e) {
            if ($e->errorCode === 'media_too_large') {
                return $tg->sendMessage($chatId, $m->describe()."\n(media too large to forward)", $replyTo);
            }
            throw $e;
        }
        $file = new DownloadedFile($file->disk, $file->path, $m->mime ?? $file->mime, $file->size, $m->filename ?? $file->filename);
        $this->trackMedia($event, $m, $file);

        try {
            if ($file->size > config('bridge.telegram.max_upload_bytes')) {
                return $tg->sendMessage($chatId, $m->describe()."\n(media too large for Telegram)", $replyTo);
            }
            $kind = match ($m->type) {
                MessageType::Image => 'photo',
                MessageType::Video => 'video',
                MessageType::Voice => 'voice',
                MessageType::Audio => 'audio',
                MessageType::Sticker => ($m->flags['animated'] ?? false) ? 'document' : 'sticker',
                default => 'document',
            };

            return $tg->sendMedia($chatId, $kind, $file, $m->text, $replyTo);
        } finally {
            $file->delete(); // temporary media never outlives the job
        }
    }

    private function trackMedia(MessageEvent $event, NormalizedMessage $m, DownloadedFile $file): void
    {
        MediaAttachment::query()->create([
            'user_id' => $event->user_id, 'message_event_id' => $event->id, 'kind' => $m->type->value,
            'mime_type' => $file->mime, 'size_bytes' => $file->size, 'original_name' => $event->user->store_message_content ? $m->filename : null,
            'disk' => $file->disk, 'path' => null, 'purged_at' => now(),
        ]);
    }

    protected function afterFailure(MessageEvent $event, string $code): void
    {
        $conn = BridgeConnection::query()->with(['whatsappIdentity', 'telegramBot'])->find($this->connectionId);
        if (! $conn) {
            return;
        }
        if (in_array($code, ['forbidden', 'chat_not_found', 'bot_identity_changed'], true)) {
            $conn->telegramBot?->update(['health_status' => 'down', 'last_error' => $code]);
        }
        // Signal refused the account itself: the owner removed the linked device from their phone.
        if ($code === 'forbidden' && $conn->telegramBot?->platform === Destinations::SIGNAL && $conn->telegramBot->signalAccount) {
            app(SignalAccountManager::class)->markRevoked($conn->telegramBot->signalAccount, 'signal_device_removed');

            return; // markRevoked pauses the bridge and tells the owner on WhatsApp
        }
        if ($conn->whatsappIdentity?->wa_id && $conn->whatsappIdentity->serviceWindowOpen()) {
            app(WhatsAppNotifier::class)->notify(
                $conn->whatsappIdentity->wa_id, 'fwd-failed',
                __('bridge.notice.forward_failed', ['bot' => '@'.$conn->telegramBot?->username], $conn->user?->locale), 300,
                (string) $event->source_message_id,
            );
        }
    }
}
