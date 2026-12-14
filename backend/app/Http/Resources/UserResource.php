<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'locale' => $this->locale,
            'store_message_content' => $this->store_message_content,
            'retention_days' => $this->retention_days,
            'notification_preferences' => $this->notification_preferences ?? ['email_on_failure' => true, 'email_on_disconnect' => true],
            'transfer_consent_at' => $this->transfer_consent_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
