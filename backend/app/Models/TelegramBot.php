<?php

namespace App\Models;

use App\Bridge\Support\Destinations;
use App\Enums\BotStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TelegramBot extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['challenge_hash'];

    protected function casts(): array
    {
        return [
            'status' => BotStatus::class,
            'telegram_id' => 'integer',
            'challenge_sent_at' => 'datetime',
            'challenge_expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'last_health_check_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'test_started_at' => 'datetime',
            'test_passed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Rows created without a platform follow the server's default destination.
        static::creating(function (TelegramBot $bot) {
            $bot->platform ??= Destinations::available()[0] ?? 'telegram';
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function telegramAccount(): BelongsTo
    {
        return $this->belongsTo(TelegramAccount::class);
    }

    public function signalAccount(): BelongsTo
    {
        return $this->belongsTo(SignalAccount::class);
    }

    /** Unique key of this destination while a bridge to it is live (see Destinations). */
    public function routeKey(): string
    {
        return Destinations::routeKey(Destinations::spaceOf($this), (int) $this->telegram_id);
    }

    /** Bots reachable through the given route space ("slack", "tgbot" or "tg:{account id}"). */
    public function scopeInSpace($query, string $space)
    {
        return match (true) {
            $space === 'slack' => $query->where('platform', 'slack'),
            str_starts_with($space, 'signal:') => $query->where('platform', 'signal')->where('signal_account_id', (int) substr($space, 7)),
            str_starts_with($space, 'tg:') => $query->where('platform', 'telegram')->where('telegram_account_id', (int) substr($space, 3)),
            default => $query->where('platform', 'telegram')->whereNull('telegram_account_id'),
        };
    }

    public function isVerified(): bool
    {
        return $this->status === BotStatus::Verified && $this->telegram_id !== null;
    }

    /**
     * Destination for bot-to-bot sendMessage. Telegram documents bot-to-bot delivery by @username (Bot API 10.0);
     * numeric ids are opt-in via TELEGRAM_ADDRESS_MODE=id. Either way the reply's chat.id is checked against telegram_id.
     */
    public function address(): int|string
    {
        if ($this->platform === 'signal') {
            return (string) $this->signal_aci; // the destination's ACI; telegram_id is its hash (SignalIds)
        }
        if ($this->platform === 'slack') {
            return (int) $this->telegram_id; // encoded Slack member id (SlackIds)
        }
        if ($this->telegram_account_id) {
            return '@'.$this->username; // resolved (and cached) by the user's own Telegram account
        }

        return config('bridge.telegram.address_mode') === 'id' && $this->telegram_id ? $this->telegram_id : '@'.$this->username;
    }

    public static function normalizeUsername(string $username): string
    {
        return ltrim(trim($username), '@');
    }
}
