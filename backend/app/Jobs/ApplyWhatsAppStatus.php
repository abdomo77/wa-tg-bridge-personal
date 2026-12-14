<?php

namespace App\Jobs;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Events\MessageEventUpdated;
use App\Models\MessageEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ApplyWhatsAppStatus implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(public readonly array $status) {}

    public function backoff(): array
    {
        return [5, 15, 60]; // status may arrive before our send job stored the wamid
    }

    public function handle(): void
    {
        $event = MessageEvent::query()
            ->where('provider_message_id', (string) ($this->status['id'] ?? ''))
            ->where('direction', MessageDirection::TelegramToWhatsApp)
            ->with('connection.whatsappIdentity')->first();
        if (! $event) {
            if ($this->attempts() < $this->tries) {
                $this->release($this->backoff()[min($this->attempts() - 1, 2)]);
            }

            return;
        }
        // Tenant check: the recipient in the status must be this user's verified identity.
        if (($this->status['recipient_id'] ?? null) !== $event->connection?->whatsappIdentity?->wa_id) {
            return;
        }
        $at = isset($this->status['timestamp']) ? now()->setTimestamp((int) $this->status['timestamp']) : now();
        match ($this->status['status'] ?? null) {
            'sent' => $event->advanceTo(MessageStatus::Sent, ['sent_at' => $event->sent_at ?? $at]),
            'delivered' => $event->advanceTo(MessageStatus::Delivered, ['delivered_at' => $at]),
            'read' => $event->advanceTo(MessageStatus::Read, ['read_at' => $at, 'delivered_at' => $event->delivered_at ?? $at]),
            'failed' => $event->advanceTo(MessageStatus::Failed, [
                'failed_at' => $at,
                'error_code' => 'wa_'.($this->status['errors'][0]['code'] ?? 'failed'),
                'error_message' => mb_substr((string) ($this->status['errors'][0]['title'] ?? 'Delivery failed'), 0, 300),
            ]),
            default => null,
        };
        MessageEventUpdated::dispatch($event);
    }
}
