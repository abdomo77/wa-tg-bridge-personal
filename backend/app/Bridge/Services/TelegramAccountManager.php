<?php

namespace App\Bridge\Services;

use App\Bridge\Support\Destinations;
use App\Bridge\Support\ProviderException;
use App\Enums\BotStatus;
use App\Models\AuditLog;
use App\Models\BridgeConnection;
use App\Models\TelegramAccount;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Lifecycle of the users' own Telegram accounts: login (QR or phone + code + 2FA password), storing the
 * session (encrypted), the bot allowlist, reconnecting after a baileys-service restart, logout and revocation.
 * Login codes and passwords pass through to baileys-service and are never stored or logged.
 */
class TelegramAccountManager
{
    public function __construct(
        private readonly ConnectionManager $connections,
        private readonly WhatsAppNotifier $notifier,
    ) {}

    /** Starts (or restarts) a login. $step: qr|start|code|password. */
    public function login(User $user, string $step, array $data): array
    {
        $account = $user->telegramAccount()->first();
        if (in_array($step, ['qr', 'start'], true)) {
            if ($account?->isActive()) {
                throw ValidationException::withMessages(['telegram' => __('bridge.telegram_account_already_linked')]);
            }
            $limit = (int) config('bridge.telegram.max_accounts');
            if (TelegramAccount::query()->where('status', 'active')->count() >= $limit) {
                throw ValidationException::withMessages(['telegram' => __('bridge.telegram_accounts_full')]);
            }
            $account ??= TelegramAccount::query()->create(['user_id' => $user->id]);
            $user->setRelation('telegramAccount', $account);
            $account->forceFill(['status' => 'pending', 'last_error' => null, 'consented_at' => now()])->save();
        } elseif (! $account || $account->isActive()) {
            throw ValidationException::withMessages(['telegram' => __('bridge.telegram_login_not_started')]);
        }

        try {
            $result = Destinations::account($account)->login($step, $data);
        } catch (ProviderException $e) {
            throw ValidationException::withMessages([array_key_first($data) ?? 'telegram' => $this->loginError($e)]);
        }

        return $this->publicStatus($this->finishIfAuthorized($account, $result) ?? $account, $result);
    }

    /** Current state for the dashboard; completes a QR login once the user scanned it. */
    public function status(User $user): array
    {
        $account = $user->telegramAccount()->first();
        if (! $account) {
            return ['status' => 'none'];
        }
        if ($account->status !== 'pending') {
            return $this->publicStatus($account);
        }
        try {
            $live = Destinations::account($account)->status();
        } catch (ProviderException) {
            return $this->publicStatus($account, ['connection' => 'service_down']);
        }

        return $this->publicStatus($this->finishIfAuthorized($account, $live) ?? $account, $live);
    }

    /** Logs the account out at Telegram, closes its bridges and forgets the session. */
    public function unlink(TelegramAccount $account, ?User $actor = null, string $reason = 'user'): void
    {
        try {
            Destinations::account($account)->logout();
        } catch (ProviderException $e) {
            Log::warning('bridge.telegram_logout_failed', ['account' => $account->id, 'code' => $e->errorCode]);
        }
        $this->closeBridges($account, $actor, 'telegram_account_removed');
        $account->bots()->whereIn('status', ['pending', 'verified'])->update(['status' => BotStatus::Revoked->value]);
        AuditLog::record('telegram.account_unlinked', $actor, $account, ['reason' => $reason], $account->user_id);
        $account->delete();
    }

    /** The user ended the session from Telegram (Devices), or Telegram did: pause the bridge and tell the user. */
    public function markRevoked(TelegramAccount $account, string $reason): void
    {
        if ($account->status === 'revoked') {
            return;
        }
        $account->forceFill(['status' => 'revoked', 'session' => null, 'last_error' => mb_substr($reason, 0, 190)])->save();
        $conns = BridgeConnection::query()->whereIn('telegram_bot_id', $account->bots()->pluck('id'))
            ->where('status', 'active')->with('whatsappIdentity', 'user')->get();
        foreach ($conns as $conn) {
            $this->connections->pause($conn);
            if ($conn->whatsappIdentity?->wa_id && $conn->whatsappIdentity->serviceWindowOpen()) {
                $this->notifier->notify($conn->whatsappIdentity->wa_id, 'tg-revoked',
                    __('bridge.notice.telegram_revoked', ['url' => config('app.url')], $conn->user?->locale), 3600);
            }
        }
        AuditLog::record('telegram.account_revoked', null, $account, ['reason' => $reason], $account->user_id);
    }

    /** Sends the current bot allowlist to baileys-service (after a bot was linked or removed). */
    public function syncAllowlist(TelegramAccount $account): void
    {
        if (! $account->isActive()) {
            return;
        }
        try {
            Destinations::account($account)->allow($account->allowedBotIds());
        } catch (ProviderException $e) {
            Log::warning('bridge.telegram_allowlist_failed', ['account' => $account->id, 'code' => $e->errorCode]);
        }
    }

    /** baileys-service restarted: hand every active session back to it. */
    public function reconnectAll(): int
    {
        $count = 0;
        foreach (TelegramAccount::query()->where('status', 'active')->cursor() as $account) {
            try {
                $res = Destinations::account($account)->connect();
                if (($res['connection'] ?? null) === 'revoked') {
                    $this->markRevoked($account, 'session_revoked');

                    continue;
                }
                $count++;
            } catch (ProviderException $e) {
                Log::warning('bridge.telegram_reconnect_failed', ['account' => $account->id, 'code' => $e->errorCode]);
            }
        }

        return $count;
    }

    public function reconnectAllLater(): void
    {
        dispatch(fn () => app(self::class)->reconnectAll())->afterResponse();
    }

    /** Stores the session once baileys-service reports a completed login. Returns the account, or null if not done. */
    private function finishIfAuthorized(TelegramAccount $account, array $live): ?TelegramAccount
    {
        if (($live['connection'] ?? null) !== 'open' || empty($live['session']) || empty($live['me']['id'])) {
            return null;
        }
        $tgUserId = (int) $live['me']['id'];
        $owner = TelegramAccount::query()->where('tg_user_id', $tgUserId)->where('id', '!=', $account->id)->first();
        if ($owner) {
            // One Telegram account per bridge user: end this new session again, keep the other user's link.
            try {
                Destinations::account($account)->logout();
            } catch (ProviderException) {
            }
            $account->forceFill(['status' => 'error', 'last_error' => 'telegram_account_in_use'])->save();

            return $account;
        }
        $account->forceFill([
            'tg_user_id' => $tgUserId,
            'username' => $live['me']['username'] ?? null,
            'display_name' => mb_substr((string) ($live['me']['name'] ?? ''), 0, 128) ?: null,
            'session' => (string) $live['session'],
            'status' => 'active',
            'last_error' => null,
            'last_seen_at' => now(),
        ])->save();
        AuditLog::record('telegram.account_linked', $account->user, $account, ['username' => $account->username]);

        // Bots linked before (same user) can be reached again through the new session.
        BridgeConnection::query()->whereIn('telegram_bot_id', $account->bots()->pluck('id'))->where('status', 'paused')
            ->get()->each(fn ($c) => rescue(fn () => $this->connections->resume($c), report: false));
        $this->syncAllowlist($account);

        return $account;
    }

    private function publicStatus(TelegramAccount $account, array $live = []): array
    {
        return array_filter([
            'status' => $account->status,
            'username' => $account->username,
            'display_name' => $account->display_name,
            'last_error' => $account->last_error,
            'linked_at' => $account->status === 'active' ? $account->updated_at?->toIso8601String() : null,
            // Live login progress from baileys-service (never the session).
            'step' => $account->status === 'pending' ? ($live['connection'] ?? null) : null,
            'qr_url' => $account->status === 'pending' ? ($live['qr_url'] ?? null) : null,
            'password_hint' => $account->status === 'pending' ? ($live['hint'] ?? null) : null,
            'via_app' => $live['via_app'] ?? null,
        ], fn ($v) => $v !== null);
    }

    private function closeBridges(TelegramAccount $account, ?User $actor, string $reason): void
    {
        BridgeConnection::query()->whereIn('telegram_bot_id', $account->bots()->pluck('id'))->whereIn('status', ['active', 'paused'])
            ->get()->each(fn ($c) => $this->connections->disconnect($c, $actor, $reason));
    }

    private function loginError(ProviderException $e): string
    {
        return match ($e->errorCode) {
            'rate_limited' => __('bridge.telegram_login_rate_limited'),
            'bad_code' => __('bridge.telegram_login_bad_code'),
            'bad_password' => __('bridge.telegram_login_bad_password'),
            'bad_phone', 'no_account' => __('bridge.telegram_login_bad_phone'),
            'bad_state' => __('bridge.telegram_login_not_started'),
            'provider_unavailable', 'connection_error', 'disabled' => __('bridge.telegram_account_unavailable'),
            default => __('bridge.telegram_login_failed'),
        };
    }
}
