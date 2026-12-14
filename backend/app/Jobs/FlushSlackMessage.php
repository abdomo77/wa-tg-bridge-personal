<?php

namespace App\Jobs;

use App\Bridge\Routing\MessageRouter;
use App\Models\WebhookEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;

/**
 * Forwards a Slack reply once it settled: only the job carrying the latest edit routes it, exactly once.
 */
class FlushSlackMessage implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(
        public readonly string $channel,
        public readonly string $ts,
        public readonly int $seq,
        public readonly string $eventId,
    ) {}

    public function backoff(): array
    {
        return [2, 10, 30, 60];
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping("slack-dm:{$this->channel}"))->releaseAfter(1)->expireAfter(120)];
    }

    public function handle(MessageRouter $router): void
    {
        $key = "slack:pending:{$this->channel}:{$this->ts}";
        $stash = Cache::get($key);
        $stash = $stash ? decrypt($stash) : null;
        if (! $stash || (int) $stash['seq'] !== $this->seq) {
            return; // a newer edit is pending: its own job forwards the final text
        }
        if (isset($stash['team'])) {
            $account = \App\Bridge\Support\Destinations::slackConfig();
            if (($account['team_id'] ?? null) !== $stash['team'] || ($account['user_id'] ?? null) !== $stash['member']) {
                Cache::forget($key);

                return;
            }
        }
        if (! Cache::add("slack:flushed:{$this->channel}:{$this->ts}", 1, now()->addDays(3))) {
            return;
        }
        try {
            foreach ($stash['messages'] as $i => $message) {
                $router->routeFromTelegram(['update_id' => "slack:{$this->channel}:{$this->ts}:{$i}", 'message' => $message], 'slack');
            }
        } catch (\Throwable $e) {
            Cache::forget("slack:flushed:{$this->channel}:{$this->ts}"); // let the retry route it
            throw $e;
        }
        Cache::forget($key);
        WebhookEvent::mark('slack', $this->eventId, 'processed');
    }
}
