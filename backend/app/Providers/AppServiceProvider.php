<?php

namespace App\Providers;

use App\Bridge\Contracts\TelegramGateway;
use App\Bridge\Contracts\WhatsAppGateway;
use App\Bridge\Providers\BaileysWhatsAppGateway;
use App\Bridge\Providers\BotApiTelegramGateway;
use App\Bridge\Providers\CloudApiWhatsAppGateway;
use App\Bridge\Providers\SlackUserGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Real provider integrations. Tests swap HTTP responses with Http::fake(), never these bindings.
        $this->app->singleton(WhatsAppGateway::class, fn () => config('bridge.whatsapp.driver') === 'baileys'
            ? new BaileysWhatsAppGateway(config('bridge.whatsapp'))
            : new CloudApiWhatsAppGateway(config('bridge.whatsapp')));
        // Destinations are picked per bot (App\Bridge\Support\Destinations): this binding is the central bridge
        // bot; Slack is one shared workspace member; Telegram accounts get a gateway per user account.
        $this->app->singleton(TelegramGateway::class, fn () => new BotApiTelegramGateway(config('bridge.telegram')));
        $this->app->bind(SlackUserGateway::class, fn () => new SlackUserGateway(\App\Bridge\Support\Destinations::slackConfig()));
    }

    public function boot(): void
    {
        // Provider-level throughput limits shared by all workers (Redis-backed cache in production).
        RateLimiter::for('whatsapp-send', fn () => Limit::perSecond(config('bridge.routing.provider_rate_per_second.whatsapp')));
        RateLimiter::for('telegram-send', fn () => Limit::perSecond(config('bridge.routing.provider_rate_per_second.telegram')));

        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(120)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('auth', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));
        // Telegram answers FLOOD_WAIT quickly: keep login attempts (QR refreshes, codes, passwords) modest per user.
        RateLimiter::for('telegram-login', fn (Request $r) => Limit::perHour(30)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('verification', fn (Request $r) => Limit::perHour(10)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('webhooks', fn (Request $r) => Limit::perMinute(3000)->by($r->ip()));
    }
}
