<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name', 'email', 'password', 'locale', 'store_message_content', 'retention_days',
        'notification_preferences', 'transfer_consent_at',
    ];

    protected $hidden = ['password', 'remember_token', 'slack_account'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'slack_account' => 'encrypted:array',
            'store_message_content' => 'boolean',
            'notification_preferences' => 'array',
            'transfer_consent_at' => 'datetime',
        ];
    }

    public function whatsappIdentities(): HasMany
    {
        return $this->hasMany(WhatsappIdentity::class);
    }

    public function telegramBots(): HasMany
    {
        return $this->hasMany(TelegramBot::class);
    }

    public function telegramAccount(): HasOne
    {
        return $this->hasOne(TelegramAccount::class);
    }

    public function signalAccount(): HasOne
    {
        return $this->hasOne(SignalAccount::class);
    }

    public function connections(): HasMany
    {
        return $this->hasMany(BridgeConnection::class);
    }

    public function messageEvents(): HasMany
    {
        return $this->hasMany(MessageEvent::class);
    }

    /** The connection that currently owns routing for this user (active or paused). */
    public function liveConnection(): HasOne
    {
        return $this->hasOne(BridgeConnection::class)->whereIn('status', ['active', 'paused'])->latestOfMany();
    }
}
