<?php

namespace App\Bridge\Services;

use App\Bridge\Support\Destinations;
use App\Enums\ConnectionStatus;
use App\Events\ConnectionStatusChanged;
use App\Models\AuditLog;
use App\Models\BridgeConnection;
use App\Models\Conversation;
use App\Models\TelegramBot;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only place that mutates bridge_connections. Every mutation that changes the routing destination
 * bumps `version`, so queued jobs created under an older version are dropped instead of delivered.
 */
class ConnectionManager
{
    public function activate(User $user, TelegramBot $bot, ?User $actor = null): BridgeConnection
    {
        abort_unless($bot->user_id === $user->id, 404);

        $identity = $user->whatsappIdentities()->whereNotNull('verified_at')->latest('verified_at')->first();
        $this->ensure($identity !== null, 'whatsapp', 'verify_whatsapp_first');
        $this->ensure($bot->isVerified(), 'telegram_bot', 'bot_not_verified');
        $this->ensure($bot->test_passed_at !== null, 'telegram_bot', 'connection_test_required');
        $this->ensure(Destinations::enabled($bot->platform), 'telegram_bot', 'destination_disabled');
        $this->ensure(! $bot->telegram_account_id || $bot->telegramAccount?->isActive(), 'telegram_bot', 'telegram_account_required');
        $this->ensure($bot->platform !== Destinations::SIGNAL || $bot->signalAccount?->isActive(), 'telegram_bot', 'signal_account_required');
        $this->ensure($user->transfer_consent_at !== null, 'consent', 'consent_required');

        return Cache::lock("user-connection:{$user->id}", 10)->block(5, function () use ($user, $bot, $identity, $actor) {
            try {
                return DB::transaction(function () use ($user, $bot, $identity, $actor) {
                    // Changing the bot: retire the existing live connection first.
                    $current = BridgeConnection::query()->where('user_id', $user->id)
                        ->whereIn('status', ['active', 'paused'])->lockForUpdate()->first();
                    if ($current && $current->telegram_bot_id === $bot->id) {
                        return $current->status === ConnectionStatus::Paused ? $this->resume($current, $actor) : $current;
                    }
                    if ($current) {
                        $this->retire($current, $actor, 'replaced');
                    }

                    $conn = BridgeConnection::query()->create([
                        'user_id' => $user->id,
                        'whatsapp_identity_id' => $identity->id,
                        'telegram_bot_id' => $bot->id,
                        'status' => ConnectionStatus::Active,
                        'version' => 1,
                        'live_telegram_id' => $bot->telegram_id,
                        'live_route_key' => $bot->routeKey(),
                        'live_whatsapp_identity_id' => $identity->id,
                        'activated_at' => now(),
                    ]);
                    Conversation::query()->create([
                        'user_id' => $user->id, 'bridge_connection_id' => $conn->id, 'connection_version' => 1,
                    ]);
                    AuditLog::record('connection.activated', $actor ?? $user, $conn, ['bot' => $bot->username]);
                    DB::afterCommit(fn () => ConnectionStatusChanged::dispatch($conn));

                    return $conn;
                });
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['telegram_bot' => __('bridge.bot_already_connected')]);
            }
        });
    }

    public function pause(BridgeConnection $conn, ?User $actor = null): BridgeConnection
    {
        $this->ensure($conn->status === ConnectionStatus::Active, 'connection', 'connection_not_active');
        $conn->update(['status' => ConnectionStatus::Paused, 'paused_at' => now()]);
        AuditLog::record('connection.paused', $actor, $conn);
        ConnectionStatusChanged::dispatch($conn);

        return $conn;
    }

    public function resume(BridgeConnection $conn, ?User $actor = null): BridgeConnection
    {
        $this->ensure($conn->status === ConnectionStatus::Paused, 'connection', 'connection_not_paused');
        $bot = $conn->telegramBot;
        $this->ensure(! $bot?->telegram_account_id || $bot->telegramAccount?->isActive(), 'telegram_bot', 'telegram_account_required');
        $this->ensure($bot?->platform !== Destinations::SIGNAL || $bot->signalAccount?->isActive(), 'telegram_bot', 'signal_account_required');
        $conn->update(['status' => ConnectionStatus::Active, 'paused_at' => null]);
        AuditLog::record('connection.resumed', $actor, $conn);
        ConnectionStatusChanged::dispatch($conn);

        return $conn;
    }

    public function disconnect(BridgeConnection $conn, ?User $actor = null, string $reason = 'user'): BridgeConnection
    {
        return DB::transaction(fn () => $this->retire($conn, $actor, $reason));
    }

    /** Disconnect every live connection that points at the given bot. */
    public function disconnectBot(TelegramBot $bot, ?User $actor = null, string $reason = 'bot_revoked'): void
    {
        BridgeConnection::query()->where('telegram_bot_id', $bot->id)->whereIn('status', ['active', 'paused'])
            ->get()->each(fn ($c) => $this->disconnect($c, $actor, $reason));
    }

    private function retire(BridgeConnection $conn, ?User $actor, string $reason): BridgeConnection
    {
        $conn->forceFill([
            'status' => ConnectionStatus::Disconnected,
            'version' => $conn->version + 1, // invalidates every queued job for this connection
            'live_telegram_id' => null,
            'live_route_key' => null,
            'live_whatsapp_identity_id' => null,
            'disconnected_at' => now(),
        ])->save();
        AuditLog::record('connection.disconnected', $actor, $conn, ['reason' => $reason]);
        DB::afterCommit(fn () => ConnectionStatusChanged::dispatch($conn));

        return $conn;
    }

    /** Conversation for the connection's current version (created lazily). */
    public function conversationFor(BridgeConnection $conn): Conversation
    {
        return Conversation::query()->firstOrCreate(
            ['bridge_connection_id' => $conn->id, 'connection_version' => $conn->version],
            ['user_id' => $conn->user_id],
        );
    }

    private function ensure(bool $cond, string $field, string $key): void
    {
        if (! $cond) {
            throw ValidationException::withMessages([$field => __("bridge.{$key}")]);
        }
    }
}
