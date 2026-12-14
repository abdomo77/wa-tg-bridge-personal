<?php

namespace App\Jobs;

use App\Bridge\Messages\NormalizedMessage;
use App\Bridge\Services\CircuitBreaker;
use App\Bridge\Services\UsageService;
use App\Bridge\Support\ProviderException;
use App\Enums\MessageStatus;
use App\Events\MessageEventUpdated;
use App\Models\BridgeConnection;
use App\Models\DeliveryAttempt;
use App\Models\MessageEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Shared delivery pipeline. Payloads are encrypted at rest in Redis / failed_jobs (ShouldBeEncrypted).
 */
abstract class ForwardJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 0;          // bounded by retryUntil + maxExceptions (rate-limit releases don't count)
    public int $maxExceptions = 6;
    public int $timeout = 180;

    public function __construct(
        public readonly int $eventId,
        public readonly int $connectionId,
        public readonly int $connectionVersion,
        public readonly array $message,
    ) {}

    abstract protected function provider(): string;

    /** Performs the provider calls; returns the provider message id. */
    abstract protected function deliver(MessageEvent $event, BridgeConnection $conn, NormalizedMessage $m): ?string;

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function backoff(): array
    {
        return [5, 20, 60, 180, 600, 1200];
    }

    public function middleware(): array
    {
        return [
            // Per-conversation ordering: one delivery at a time per connection.
            (new WithoutOverlapping("conn:{$this->connectionId}:{$this->provider()}"))->releaseAfter(1)->expireAfter(300),
            new RateLimited($this->provider().'-send'),
        ];
    }

    public function handle(CircuitBreaker $breaker, UsageService $usage): void
    {
        $event = MessageEvent::query()->find($this->eventId);
        if (! $event || in_array($event->status, [MessageStatus::Sent, MessageStatus::Delivered, MessageStatus::Read, MessageStatus::Dropped], true)) {
            return; // idempotent: already handled
        }

        // Stale-routing guard: the connection must still be active AND on the same version.
        $conn = BridgeConnection::query()->with(['telegramBot', 'whatsappIdentity', 'user'])->find($this->connectionId);
        if (! $conn || $conn->user_id !== $event->user_id || ! $conn->acceptsVersion($this->connectionVersion)) {
            $event->update(['status' => MessageStatus::Dropped, 'error_code' => 'connection_changed']);
            MessageEventUpdated::dispatch($event);

            return;
        }

        if ($breaker->isOpen($this->provider())) {
            $this->release(config('bridge.routing.circuit_breaker.cooldown_seconds'));

            return;
        }

        $started = microtime(true);
        $event->increment('attempts');
        try {
            $providerId = $this->deliver($event, $conn, NormalizedMessage::fromArray($this->message));
        } catch (ProviderException $e) {
            $willRetry = $e->retryable && $this->attempts() < 10;
            $this->logAttempt($event, $willRetry ? 'retry' : 'failed', $e->httpStatus, $e->errorCode, $started);
            if ($e->errorCode === 'provider_unavailable' || $e->errorCode === 'connection_error') {
                $breaker->recordFailure($this->provider());
            }
            if ($willRetry) {
                $event->update(['error_code' => $e->errorCode, 'error_message' => $e->getMessage()]);
                $this->release($e->retryAfter ?? $this->backoff()[min(max($this->attempts() - 1, 0), 5)]);

                return;
            }
            $this->markFailed($event, $e->errorCode, $e->getMessage());

            return;
        }

        $breaker->recordSuccess($this->provider());
        $latency = $event->received_at ? (int) max(0, $event->received_at->diffInMilliseconds(now())) : null;
        $event->advanceTo(MessageStatus::Sent, [
            'provider_message_id' => $providerId,
            'sent_at' => now(),
            'duration_ms' => $latency,
            'error_code' => null,
            'error_message' => null,
        ]);
        $this->logAttempt($event, 'success', 200, null, $started);
        $usage->record($event->user_id, $event->direction, $latency);
        Cache::forget("retry:{$event->id}");
        MessageEventUpdated::dispatch($event);
    }

    public function failed(?Throwable $e): void
    {
        $event = MessageEvent::query()->find($this->eventId);
        if ($event && ! in_array($event->status, [MessageStatus::Sent, MessageStatus::Delivered, MessageStatus::Read, MessageStatus::Dropped, MessageStatus::Failed], true)) {
            $this->markFailed($event, $e instanceof ProviderException ? $e->errorCode : 'job_failed', 'Delivery failed after retries');
        }
    }

    protected function markFailed(MessageEvent $event, string $code, string $message): void
    {
        $event->update([
            'status' => MessageStatus::Failed, 'error_code' => $code,
            'error_message' => mb_substr($message, 0, 500), 'failed_at' => now(),
        ]);
        // Keep the encrypted payload for a manual retry from the dashboard (24h).
        Cache::put("retry:{$event->id}", encrypt([
            'class' => static::class, 'connection_id' => $this->connectionId,
            'version' => $this->connectionVersion, 'message' => $this->message,
        ]), now()->addDay());
        app(UsageService::class)->record($event->user_id, $event->direction, failed: true);
        MessageEventUpdated::dispatch($event);
        $this->afterFailure($event, $code);
    }

    protected function afterFailure(MessageEvent $event, string $code): void {}

    private function logAttempt(MessageEvent $event, string $outcome, ?int $http, ?string $error, float $started): void
    {
        DeliveryAttempt::query()->create([
            'message_event_id' => $event->id,
            'attempt' => $event->attempts,
            'provider' => $this->provider(),
            'outcome' => $outcome,
            'http_status' => $http,
            'error' => $error,
            'duration_ms' => (int) ((microtime(true) - $started) * 1000),
        ]);
    }
}
