<?php

namespace App\Bridge\Support;

use App\Bridge\Contracts\TelegramGateway;
use App\Bridge\Providers\AccountTelegramGateway;
use App\Bridge\Providers\SignalGateway;
use App\Bridge\Providers\SlackUserGateway;
use App\Models\SignalAccount;
use App\Models\TelegramAccount;
use App\Models\TelegramBot;

/**
 * Where a user's messages go. Each bot records its platform ("telegram" or "slack"); in Telegram account mode
 * it also records the user's own Telegram account that talks to it. This class picks the matching gateway.
 *
 * Route keys distinguish destinations:
 *   tg:{telegram_account_id}:{bot id}  ·  tgbot:{bot id}  ·  slack:{encoded member id}
 *   signal:{signal_account_id}:{hashed ACI}  (the owner's own Signal account writes to a number or username)
 */
class Destinations
{
    public const TELEGRAM = 'telegram';

    public const SLACK = 'slack';

    public const SIGNAL = 'signal';

    /** @return list<string> platforms users may pick, in display order */
    public static function available(): array
    {
        $listed = (array) config('bridge.destinations');
        // Signal needs no install-time secret: the owner links their own account by QR. runtime/start.sh turns it
        // off when signal-cli is not in the image (no Linux arm64 build).
        if (config('bridge.signal.enabled')) {
            $listed[] = self::SIGNAL;
        }

        return array_values(array_intersect([self::TELEGRAM, self::SLACK, self::SIGNAL], $listed));
    }

    public static function enabled(string $platform): bool
    {
        return in_array($platform, self::available(), true);
    }

    /** "bot" (central bridge bot, Bot-to-Bot) or "account" (each user's own Telegram account). */
    public static function telegramMode(): string
    {
        return config('bridge.telegram.driver') === 'bot' ? 'bot' : 'account';
    }

    public static function gateway(TelegramBot $bot): TelegramGateway
    {
        if ($bot->platform === self::SLACK) {
            return self::slack();
        }
        if ($bot->platform === self::SIGNAL) {
            return self::signal($bot->signalAccount ?? SignalAccount::query()->findOrFail($bot->signal_account_id));
        }
        if ($bot->telegram_account_id) {
            return self::account($bot->telegramAccount ?? TelegramAccount::query()->findOrFail($bot->telegram_account_id));
        }

        return app(TelegramGateway::class); // central bridge bot
    }

    // Read per operation so a running queue worker sees account changes immediately.
    public static function slackConfig(): array
    {
        $account = \App\Models\User::query()->select('slack_account')->first()?->slack_account;

        return ($account ?? []) + config('bridge.slack');
    }

    public static function slack(): SlackUserGateway
    {
        return app(SlackUserGateway::class);
    }

    public static function signal(SignalAccount $account): SignalGateway
    {
        return new SignalGateway((array) config('bridge.signal'), $account);
    }

    public static function account(TelegramAccount $account): AccountTelegramGateway
    {
        return new AccountTelegramGateway(config('bridge.telegram'), $account);
    }

    /** Namespace of the ids that reach the router: "slack", "tgbot", "tg:{account id}" or "signal:{account id}". */
    public static function spaceOf(TelegramBot $bot): string
    {
        return match (true) {
            $bot->platform === self::SLACK => 'slack',
            $bot->platform === self::SIGNAL => 'signal:'.$bot->signal_account_id,
            (bool) $bot->telegram_account_id => 'tg:'.$bot->telegram_account_id,
            default => 'tgbot',
        };
    }

    public static function routeKey(string $space, int $destinationId): string
    {
        return $space.':'.$destinationId;
    }
}
