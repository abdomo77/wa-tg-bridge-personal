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

class ProcessWhatsAppWebhook implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(public readonly array $message) {}

    public function backoff(): array
    {
        return [2, 10, 30, 60];
    }

    public function middleware(): array
    {
        // Serialize per sender so consecutive messages keep their order.
        return [(new WithoutOverlapping('wa-sender:'.($this->message['from'] ?? '')))->releaseAfter(1)->expireAfter(120)];
    }

    public function handle(MessageRouter $router): void
    {
        $result = $router->routeFromWhatsApp($this->message);
        WebhookEvent::mark('whatsapp', (string) $this->message['id'], $result->outcome === 'ignored' ? 'ignored' : 'processed');
    }
}
