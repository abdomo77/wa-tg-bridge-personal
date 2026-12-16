<?php

namespace App\Bridge\Services;

use App\Bridge\Signal\SignalEventStream;
use App\Bridge\Support\Destinations;
use App\Bridge\Support\ProviderException;
use App\Enums\BotStatus;
use App\Jobs\FinishSignalLink;
use App\Models\AuditLog;
use App\Models\BridgeConnection;
use App\Models\SignalAccount;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Lifecycle of the owner's own Signal account, linked as a device of the signal-cli daemon that runs inside
 * the bridge container (runtime/start.sh, keys under /state/signal):
 *  1. link(): signal-cli's startLink gives a sgnl://linkdevice URI, shown to the user as a QR code;
 *  2. FinishSignalLink waits (finishLink) until the user scans it in Signal → Settings → Linked devices;
 *  3. the account's number and ACI are stored; its keys stay in /state/signal.
 * Unlinking deletes the keys from /state/signal; the user removes the device from their phone's list.
 */
class SignalAccountManager
{
    public function __construct(
        private readonly ConnectionManager $connections,
        private readonly WhatsAppNotifier $notifier,
    ) {}

    public function status(User $user): ?array
    {
        $account = $user->signalAccount()->first();
        if (! $account) {
            return null;
        }
        $waiting = $account->status === 'pending' && $account->device_link_uri && $account->link_expires_at?->isFuture();

        return array_filter([
            'status' => $account->status === 'pending' && ! $waiting ? 'expired' : $account->status,
            'number' => $account->number,
            'last_error' => $account->last_error,
            'linked_at' => $account->status === 'active' ? $account->updated_at?->toIso8601String() : null,
            // The QR code of a link in progress (only ever shown to its owner).
            'link_uri' => $waiting ? $account->device_link_uri : null,
            'link_expires_at' => $waiting ? $account->link_expires_at->toIso8601String() : null,
        ], fn ($v) => $v !== null);
    }

    /** Starts (or restarts) linking: returns the status with a fresh QR code. */
    public function link(User $user): array
    {
        $account = $user->signalAccount()->first();
        if ($account?->isActive()) {
            throw ValidationException::withMessages(['signal' => __('bridge.signal_account_already_linked')]);
        }
        $account ??= SignalAccount::query()->create(['user_id' => $user->id]);
        try {
            $uri = Destinations::signal($account)->startLink();
        } catch (ProviderException $e) {
            Log::warning('bridge.signal_link_start_failed', ['account' => $account->id, 'code' => $e->errorCode]);
            throw ValidationException::withMessages(['signal' => __('bridge.signal_unavailable')]);
        }
        $account->forceFill([
            'status' => 'pending',
            'device_link_uri' => $uri,
            'link_expires_at' => now()->addSeconds((int) config('bridge.signal.link_timeout_seconds')),
            'last_error' => null,
            'consented_at' => now(),
        ])->save();
        FinishSignalLink::dispatch($account->id, $uri);

        return $this->status($user);
    }

    /** Run by FinishSignalLink: waits for the scan, then stores the account. */
    public function finish(SignalAccount $account, string $uri): void
    {
        $started = microtime(true);
        try {
            $linked = Destinations::signal($account)->finishLink($uri);
        } catch (ProviderException $e) {
            $account->refresh();
            if ($account->status === 'pending' && $account->device_link_uri === $uri) {
                // A quick failure means the daemon is down; after a long wait nobody scanned the code.
                $down = in_array($e->errorCode, ['provider_unavailable', 'connection_error'], true) && microtime(true) - $started < 10;
                $account->forceFill([
                    'status' => 'expired',
                    'device_link_uri' => null,
                    'last_error' => $down ? 'signal_unavailable' : 'signal_link_expired',
                ])->save();
            }

            return;
        }
        $account->refresh();
        if ($account->device_link_uri !== $uri) {
            return; // the user asked for a newer QR code meanwhile; that one wins
        }
        $account->forceFill([
            'number' => $linked['number'],
            'aci' => $linked['aci'],
            'status' => 'active',
            'device_link_uri' => null,
            'link_expires_at' => null,
            'last_error' => null,
            'last_seen_at' => now(),
        ])->save();
        AuditLog::record('signal.account_linked', $account->user, $account);
        SignalEventStream::accountsChanged(); // the listener reconnects so the new account's messages are streamed

        // Destinations linked before (same user, same Signal account) can be reached again.
        BridgeConnection::query()->whereIn('telegram_bot_id', $account->bots()->pluck('id'))->where('status', 'paused')
            ->get()->each(fn ($c) => rescue(fn () => $this->connections->resume($c), report: false));
    }

    /** Closes the bridges, deletes the keys from the signal-cli volume and forgets the account. */
    public function unlink(SignalAccount $account, ?User $actor = null, string $reason = 'user'): void
    {
        foreach ($account->bots()->whereIn('status', [BotStatus::Pending, BotStatus::Verified])->get() as $bot) {
            $this->connections->disconnectBot($bot, $actor, 'signal_unlinked');
            $bot->update(['status' => BotStatus::Revoked, 'last_error' => 'signal_account_required']);
        }
        if ($account->aci) {
            try {
                Destinations::signal($account)->deleteLocalData();
            } catch (ProviderException $e) {
                Log::warning('bridge.signal_delete_failed', ['account' => $account->id, 'code' => $e->errorCode]);
            }
        }
        AuditLog::record('signal.account_unlinked', $actor, $account, ['reason' => $reason], $account->user_id);
        $account->delete();
    }

    /**
     * Deletes accounts the daemon holds without an active row here: a QR scanned after the bridge stopped
     * waiting, or a link replaced by another user's. Skipped while a link may still be completing.
     *
     * @return int accounts deleted
     */
    public function sweepOrphans(): int
    {
        if (SignalAccount::query()->where('updated_at', '>', now()->subMinutes(3))->whereIn('status', ['pending', 'expired', 'error'])->exists()) {
            return 0;
        }
        $gateway = Destinations::signal(new SignalAccount);
        $known = SignalAccount::query()->where('status', '!=', 'pending')->whereNotNull('aci')->get(['number', 'aci'])
            ->flatMap(fn ($a) => [$a->number, $a->aci])->filter()->map(fn ($id) => strtolower((string) $id))->all();
        $deleted = 0;
        foreach ($gateway->listAccounts() as $held) {
            // Known by number OR ACI: a user who changed their phone number keeps their ACI.
            if (in_array(strtolower((string) $held['number']), $known, true) || in_array((string) $held['aci'], $known, true)) {
                continue;
            }
            try {
                $gateway->deleteAccountData((string) ($held['number'] ?: $held['aci']));
                $deleted++;
                AuditLog::record('signal.orphan_deleted', null, null, []);
            } catch (ProviderException $e) {
                Log::warning('bridge.signal_sweep_failed', ['code' => $e->errorCode]);
            }
        }

        return $deleted;
    }

    /** Signal refused the account (device removed from the phone): pause the bridge and tell the user. */
    public function markRevoked(SignalAccount $account, string $reason): void
    {
        if ($account->status === 'revoked') {
            return;
        }
        $account->forceFill(['status' => 'revoked', 'last_error' => mb_substr($reason, 0, 190)])->save();
        $conns = BridgeConnection::query()->whereIn('telegram_bot_id', $account->bots()->pluck('id'))
            ->where('status', 'active')->with('whatsappIdentity', 'user')->get();
        foreach ($conns as $conn) {
            $this->connections->pause($conn);
            if ($conn->whatsappIdentity?->wa_id && $conn->whatsappIdentity->serviceWindowOpen()) {
                $this->notifier->notify($conn->whatsappIdentity->wa_id, 'signal-revoked',
                    __('bridge.notice.signal_revoked', ['url' => config('app.url')], $conn->user?->locale), 3600);
            }
        }
        AuditLog::record('signal.account_revoked', null, $account, ['reason' => $reason], $account->user_id);
    }
}
