<?php

namespace App\Models;

use App\Enums\ConnectionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BridgeConnection extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => ConnectionStatus::class,
            'version' => 'integer',
            'activated_at' => 'datetime',
            'paused_at' => 'datetime',
            'disconnected_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function whatsappIdentity(): BelongsTo
    {
        return $this->belongsTo(WhatsappIdentity::class);
    }

    public function telegramBot(): BelongsTo
    {
        return $this->belongsTo(TelegramBot::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function isActive(): bool
    {
        return $this->status === ConnectionStatus::Active;
    }

    /** True when a message queued under $version may still be delivered. */
    public function acceptsVersion(int $version): bool
    {
        return $this->isActive() && $this->version === $version;
    }
}
