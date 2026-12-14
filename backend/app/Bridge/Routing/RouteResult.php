<?php

namespace App\Bridge\Routing;

use App\Models\MessageEvent;

final class RouteResult
{
    private function __construct(public readonly string $outcome, public readonly ?string $reason = null, public readonly ?MessageEvent $event = null) {}

    public static function queued(MessageEvent $e): self { return new self('queued', null, $e); }
    public static function held(MessageEvent $e): self { return new self('held', 'window_closed', $e); }
    public static function dropped(MessageEvent $e): self { return new self('dropped', $e->error_code, $e); }
    public static function ignored(string $reason): self { return new self('ignored', $reason); }
    public static function handled(string $reason): self { return new self('handled', $reason); }
}
