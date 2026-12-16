<?php

namespace App\Jobs;

use App\Bridge\Services\SignalAccountManager;
use App\Models\SignalAccount;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Waits for the user to scan their Signal QR code (signal-cli's finishLink blocks until then, or until the link
 * expires). Runs once: a new QR code is a new job. Its timeout stays below the database queue's retry_after
 * (90 s). It runs on its own queue ("signal-link"), served by a second worker in runtime/start.sh, so the wait
 * never holds up the single worker that forwards messages.
 */
class FinishSignalLink implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 88;

    public function __construct(public readonly int $accountId, public readonly string $uri)
    {
        $this->onQueue('signal-link');
    }

    public function handle(SignalAccountManager $manager): void
    {
        $account = SignalAccount::query()->find($this->accountId);
        if ($account && $account->status === 'pending' && $account->device_link_uri === $this->uri) {
            $manager->finish($account, $this->uri);
        }
    }
}
