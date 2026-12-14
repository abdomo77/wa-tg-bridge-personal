<?php

namespace App\Console\Commands;

use App\Bridge\Contracts\TelegramGateway;
use Illuminate\Console\Command;

class SetTelegramWebhook extends Command
{
    protected $signature = 'bridge:telegram-webhook {--url= : Public base URL (defaults to APP_URL)} {--info : Only show current webhook info}';

    protected $description = 'Register the webhook of the CENTRAL bridge bot (never touches users\' bots)';

    public function handle(TelegramGateway $telegram): int
    {
        if (! config('bridge.telegram.bot_token')) {
            $this->error('TELEGRAM_BOT_TOKEN is empty in .env: create the central bot with @BotFather first. Webhook not set.');

            return self::FAILURE;
        }
        if ($this->option('info')) {
            $this->line(json_encode($telegram->getWebhookInfo(), JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }
        $secret = (string) config('bridge.telegram.webhook_secret');
        if (strlen($secret) < 16) {
            $this->error('Set TELEGRAM_WEBHOOK_SECRET (16+ chars, A-Z a-z 0-9 _ -) first.');

            return self::FAILURE;
        }
        $url = rtrim($this->option('url') ?: config('app.url'), '/').'/webhooks/telegram';
        $telegram->setWebhook($url, $secret);
        $this->info("Webhook set to {$url}");

        return self::SUCCESS;
    }
}
