<?php

namespace App\Events;

use App\Models\MessageEvent;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** Live dashboard update. Never carries message content. */
class MessageEventUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public MessageEvent $event) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('users.'.$this->event->user_id)];
    }

    public function broadcastAs(): string
    {
        return 'message.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'id' => $this->event->id,
            'direction' => $this->event->direction->value,
            'type' => $this->event->type->value,
            'status' => $this->event->status->value,
            'error_code' => $this->event->error_code,
            'duration_ms' => $this->event->duration_ms,
            'created_at' => $this->event->created_at?->toIso8601String(),
        ];
    }
}
