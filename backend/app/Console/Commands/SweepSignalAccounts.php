<?php

namespace App\Console\Commands;

use App\Bridge\Services\SignalAccountManager;
use App\Bridge\Support\ProviderException;
use Illuminate\Console\Command;

/**
 * Deletes Signal accounts that signal-cli holds but no bridge user owns (e.g. a QR code scanned after the bridge
 * stopped waiting): otherwise that personal account would stay linked, with its keys in the volume.
 */
class SweepSignalAccounts extends Command
{
    protected $signature = 'bridge:signal-sweep';

    protected $description = 'Delete Signal accounts in signal-cli that no bridge user owns';

    public function handle(SignalAccountManager $accounts): int
    {
        try {
            $this->info('Deleted '.$accounts->sweepOrphans().' orphaned Signal account(s)');
        } catch (ProviderException $e) {
            $this->warn('signal-cli unavailable: '.$e->errorCode);
        }

        return self::SUCCESS;
    }
}
