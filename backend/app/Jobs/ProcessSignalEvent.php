<?php

namespace App\Jobs;

use App\Bridge\Signal\SignalInbound;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** One message of a Signal destination, queued by bridge:signal-listen (already filtered to known senders). */
class ProcessSignalEvent implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(public readonly string $account, public readonly array $envelope) {}

    public function backoff(): array
    {
        return [2, 10, 30, 60];
    }

    /** In order per sender, like Telegram updates. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('signal-sender:'.$this->account.':'.($this->envelope['sourceUuid'] ?? '0')))->releaseAfter(1)->expireAfter(120)];
    }

    public function handle(SignalInbound $inbound): void
    {
        $inbound->route($this->account, $this->envelope);
    }
}
