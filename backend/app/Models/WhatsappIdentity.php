<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappIdentity extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['verification_code_hash'];

    protected function casts(): array
    {
        return [
            'code_expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'last_inbound_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null && $this->wa_id !== null;
    }

    public function serviceWindowOpen(): bool
    {
        // WhatsApp Web (baileys driver) has no 24h customer-service window.
        if (config('bridge.whatsapp.driver') === 'baileys') {
            return true;
        }

        return $this->last_inbound_at !== null
            && $this->last_inbound_at->gt(now()->subHours(config('bridge.whatsapp.service_window_hours')));
    }

    /** Digits only, as WhatsApp sends "from". */
    public function digits(): string
    {
        return ltrim($this->phone_e164, '+');
    }
}
