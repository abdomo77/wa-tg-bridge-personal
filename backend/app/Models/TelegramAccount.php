<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A user's own Telegram account, linked by QR or phone login and run by baileys-service. The bridge talks to the
 * user's bot from it, so the conversation also lives in the user's Telegram.
 *
 * The session grants FULL access to the account: it is encrypted with APP_KEY and never serialized.
 */
class TelegramAccount extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['session'];

    protected function casts(): array
    {
        return [
            'session' => 'encrypted',
            'tg_user_id' => 'integer',
            'last_seen_at' => 'datetime',
            'consented_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function bots(): HasMany
    {
        return $this->hasMany(TelegramBot::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && $this->session !== null;
    }

    /** Ids of the bots this account may receive messages from: everything else is dropped by baileys-service. */
    public function allowedBotIds(): array
    {
        return $this->bots()->where('status', 'verified')->whereNotNull('telegram_id')
            ->pluck('telegram_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
    }
}
