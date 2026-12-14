<?php

namespace App\Bridge\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Simple distributed circuit breaker (state in the shared cache / Redis).
 * Opens after N transient failures inside a window; stays open for a cooldown, then lets traffic through again.
 */
class CircuitBreaker
{
    public function isOpen(string $provider): bool
    {
        return Cache::has("cb:{$provider}:open");
    }

    public function recordFailure(string $provider): void
    {
        $cfg = config('bridge.routing.circuit_breaker');
        $key = "cb:{$provider}:failures";
        Cache::add($key, 0, $cfg['window_seconds']);
        $count = Cache::increment($key);
        if ($count >= $cfg['failure_threshold']) {
            Cache::put("cb:{$provider}:open", now()->toIso8601String(), $cfg['cooldown_seconds']);
            Cache::forget($key);
        }
    }

    public function recordSuccess(string $provider): void
    {
        Cache::forget("cb:{$provider}:failures");
    }

    public function status(string $provider): array
    {
        return [
            'provider' => $provider,
            'state' => $this->isOpen($provider) ? 'open' : 'closed',
            'recent_failures' => (int) Cache::get("cb:{$provider}:failures", 0),
            'opened_at' => Cache::get("cb:{$provider}:open"),
        ];
    }
}
