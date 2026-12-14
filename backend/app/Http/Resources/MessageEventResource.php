<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Cache;

class MessageEventResource extends JsonResource
{

    public function toArray(Request $request): array
    {
        $showContent = $this->user?->store_message_content && $request->user()?->id === $this->user_id;

        return [
            'id' => $this->id,
            'correlation_id' => $this->correlation_id,
            'direction' => $this->direction->value,
            'type' => $this->type->value,
            'status' => $this->status->value,
            'error_code' => $this->error_code,
            'error_message' => $this->error_message,
            'attempts' => $this->attempts,
            'duration_ms' => $this->duration_ms,
            'is_test' => $this->is_test,
            'retry_available' => $this->status->isRetryable() && Cache::has("retry:{$this->id}"),
            'content' => $showContent ? $this->content : null,
            'received_at' => $this->received_at?->toIso8601String(),
            'sent_at' => $this->sent_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'delivery_attempts' => $this->whenLoaded('attempts', fn () => $this->attempts()->get(['attempt', 'provider', 'outcome', 'http_status', 'error', 'duration_ms', 'created_at'])),
        ];
    }
}
