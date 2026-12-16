<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The owner's own Signal account, linked as a device of the signal-cli daemon (QR scanned in Signal → Settings →
 * Linked devices). The bridge writes to the user's destination from it. Its keys live in /state/signal.
 *
 * The daemon receives EVERYTHING the account receives (friends, groups, messages typed on the phone): only
 * messages from the verified destinations are ever read (destinationAcis).
 */
class SignalAccount extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['device_link_uri'];

    protected function casts(): array
    {
        return [
            'link_expires_at' => 'datetime',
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
        return $this->status === 'active' && $this->aci !== null;
    }

    /** How signal-cli addresses this account in multi-account mode: its number, else its ACI. */
    public function identifier(): string
    {
        return (string) ($this->number ?: $this->aci);
    }

    /** Lower-cased ACIs of the verified destinations: messages from anyone else are dropped. */
    public function destinationAcis(): array
    {
        return $this->bots()->where('platform', 'signal')->where('status', 'verified')->whereNotNull('signal_aci')
            ->pluck('signal_aci')->map(fn ($a) => strtolower((string) $a))->unique()->values()->all();
    }
}
