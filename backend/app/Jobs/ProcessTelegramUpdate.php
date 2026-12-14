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

class ProcessTelegramUpdate implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @param  string  $space  "tgbot" for the central bridge bot, "tg:{account id}" for a user's Telegram account */
    public function __construct(public readonly array $update, public readonly string $space = 'tgbot') {}

    public function backoff(): array
    {
        return [2, 10, 30, 60];
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('tg-sender:'.$this->space.':'.($this->update['message']['from']['id'] ?? $this->update['message_reaction']['user']['id'] ?? '0')))->releaseAfter(1)->expireAfter(120)];
    }

    public function handle(MessageRouter $router): void
    {
        $result = $router->routeFromTelegram($this->update, $this->space);
        $id = (string) $this->update['update_id'];
        WebhookEvent::mark('telegram', $this->space === 'tgbot' ? $id : $this->space.':'.$id, $result->outcome === 'ignored' ? 'ignored' : 'processed');
    }
}
