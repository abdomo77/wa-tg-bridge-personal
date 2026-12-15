<?php

namespace App\Console\Commands;

use App\Bridge\Contracts\WhatsAppGateway;
use App\Bridge\Support\Destinations;
use App\Models\TelegramAccount;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Live pre-flight check against the REAL providers. Never prints tokens or secrets.
 * Run it after filling the real credentials in .env and before testing a real message.
 */
class BridgeDoctor extends Command
{
    protected $signature = 'bridge:doctor {--url= : Public HTTPS base URL that the providers will call (defaults to APP_URL)}';

    protected $description = 'Check real WhatsApp Cloud API / Telegram credentials and webhook setup (live calls)';

    private int $failures = 0;

    public function handle(): int
    {
        $wa = config('bridge.whatsapp');
        $tg = config('bridge.telegram');
        $base = rtrim($this->option('url') ?: (string) config('app.url'), '/');

        $this->info('== Local configuration ==');
        $destinations = Destinations::available();
        $this->line('  Destinations offered to users: '.(implode(', ', $destinations) ?: 'none (set BRIDGE_DESTINATIONS)'));
        $telegram = in_array('telegram', $destinations, true);
        $slack = in_array('slack', $destinations, true) && (! $telegram || ! empty(Destinations::slackConfig()['user_token']));
        $account = $telegram && Destinations::telegramMode() === 'account';
        $needsPublicUrl = ($telegram && ! $account) || $slack || ($wa['driver'] ?? 'cloud') !== 'baileys';
        if ($needsPublicUrl) {
            $this->check(str_starts_with($base, 'https://'), "Public URL is HTTPS ({$base})", 'Providers only call HTTPS webhooks. Start a tunnel and pass --url=https://... or set APP_URL.');
        } else {
            $this->line('  No public URL needed: both WhatsApp and Telegram go through baileys-service.');
        }
        $this->check(config('queue.default') !== 'sync', 'Queue driver is asynchronous ('.config('queue.default').')', 'Set QUEUE_CONNECTION=database or redis and run a worker.');
        if ($telegram && ! $account) {
            $this->check(strlen((string) $tg['webhook_secret']) >= 16, 'TELEGRAM_WEBHOOK_SECRET is set (16+ chars)', 'Set a random TELEGRAM_WEBHOOK_SECRET.');
        }
        $baileys = ($wa['driver'] ?? 'cloud') === 'baileys';
        $this->line('  WhatsApp driver: '.($baileys ? 'baileys (unofficial WhatsApp Web)' : 'cloud (official Meta Cloud API)'));
        if ($baileys) {
            $this->check(strlen((string) $wa['baileys_secret']) >= 16, 'BAILEYS_SECRET is set (16+ chars)', 'Set the same random BAILEYS_SECRET in backend/.env and for baileys-service.');
        } else {
            $this->check(strlen((string) $wa['verify_token']) >= 8, 'WHATSAPP_VERIFY_TOKEN is set', 'Set a random WHATSAPP_VERIFY_TOKEN and paste the same value in the Meta webhook settings.');
            $this->check(strlen((string) $wa['app_secret']) >= 16 && ! str_starts_with((string) $wa['app_secret'], 'local-'), 'WHATSAPP_APP_SECRET looks real', 'Copy App secret from Meta App Dashboard → App settings → Basic.');
        }

        $this->newLine();
        if ($slack) {
            $this->info('== Slack destination (live) ==');
            $this->slack($base);
            $this->newLine();
        }
        if ($account) {
            $this->info('== Telegram user accounts (baileys-service, live) ==');
            $this->telegramAccount();
        } elseif ($telegram) {
            $this->info('== Telegram (live) ==');
            $this->telegram($tg, $base);
        }

        $this->newLine();
        if ($baileys) {
            $this->info('== WhatsApp Web session (baileys-service, live) ==');
            $this->baileys();
        } else {
            $this->info('== WhatsApp Cloud API (live) ==');
            $this->whatsapp($wa);

            $this->newLine();
            $this->line('Meta webhook (set manually in App Dashboard → WhatsApp → Configuration):');
            $this->line("  Callback URL : {$base}/webhooks/whatsapp");
            $this->line('  Verify token : the value of WHATSAPP_VERIFY_TOKEN');
            $this->line('  Subscribe to : messages');
        }

        $this->newLine();
        if ($this->failures) {
            $this->error("{$this->failures} problem(s) found. Fix them before testing a real message.");

            return self::FAILURE;
        }
        $this->info('All checks passed. Now send a real message to verify end-to-end delivery.');

        return self::SUCCESS;
    }

    private function telegram(array $tg, string $base): void
    {
        if (! $tg['bot_token']) {
            $this->check(false, 'TELEGRAM_BOT_TOKEN', 'Create the central bot with @BotFather and put its token in TELEGRAM_BOT_TOKEN.');

            return;
        }
        $api = rtrim($tg['api_url'], '/').'/bot'.$tg['bot_token'].'/';
        $me = $this->get(fn () => Http::timeout(15)->get($api.'getMe'), 'telegram');
        if (! ($me['ok'] ?? false)) {
            $this->check(false, 'getMe', 'Telegram rejected the token: '.($me['description'] ?? 'unknown error'));

            return;
        }
        $bot = $me['result'];
        $this->check(true, "Token valid → @{$bot['username']} (id {$bot['id']})");
        $this->check((string) $bot['id'] === (string) $tg['bot_id'], 'TELEGRAM_BOT_ID matches', "Set TELEGRAM_BOT_ID={$bot['id']}");
        $this->check(strcasecmp($bot['username'], ltrim((string) $tg['bot_username'], '@')) === 0, 'TELEGRAM_BOT_USERNAME matches', "Set TELEGRAM_BOT_USERNAME={$bot['username']}");
        $this->line('  ! Bot-to-Bot Communication Mode cannot be read through the API: confirm it is ON in @BotFather for this bot and for every user bot.');

        $info = $this->get(fn () => Http::timeout(15)->get($api.'getWebhookInfo'), 'telegram')['result'] ?? [];
        $expected = $base.'/webhooks/telegram';
        $this->check(($info['url'] ?? '') === $expected, 'Webhook URL = '.($info['url'] ?: '(none)'), "Run: php artisan bridge:telegram-webhook --url={$base}");
        if (! empty($info['last_error_message'])) {
            $this->check(false, 'Last webhook delivery', $info['last_error_message'].' (at '.date('c', $info['last_error_date'] ?? 0).')');
        }
        if (($info['pending_update_count'] ?? 0) > 0) {
            $this->line("  ! {$info['pending_update_count']} pending update(s) waiting to be delivered");
        }
    }

    private function whatsapp(array $wa): void
    {
        if (! $wa['access_token'] || ! $wa['phone_number_id'] || $wa['phone_number_id'] === 'local-phone-id') {
            $this->check(false, 'WHATSAPP_ACCESS_TOKEN / WHATSAPP_PHONE_NUMBER_ID', 'Copy them from App Dashboard → WhatsApp → API Setup.');

            return;
        }
        $graph = rtrim($wa['graph_url'], '/').'/'.$wa['graph_version'].'/';
        $res = $this->get(fn () => Http::withToken($wa['access_token'])->timeout(15)
            ->get($graph.$wa['phone_number_id'], ['fields' => 'display_phone_number,verified_name,quality_rating,code_verification_status']), 'whatsapp');
        if (isset($res['error'])) {
            $this->check(false, 'Phone number lookup', 'Meta error '.($res['error']['code'] ?? '?').': '.($res['error']['message'] ?? 'unknown'));

            return;
        }
        $display = preg_replace('/\D+/', '', (string) ($res['display_phone_number'] ?? ''));
        $this->check(true, 'Token valid → '.($res['verified_name'] ?? '?').' ('.($res['display_phone_number'] ?? '?').', quality '.($res['quality_rating'] ?? '?').')');
        $this->check($display === preg_replace('/\D+/', '', (string) $wa['business_number']), 'WHATSAPP_BUSINESS_NUMBER matches', "Set WHATSAPP_BUSINESS_NUMBER={$display}");
        $this->line('  ! Test numbers can only message recipients added under "To" in API Setup (max 5).');
    }

    private function slack(string $base): void
    {
        $cfg = Destinations::slackConfig();
        $this->check(str_starts_with((string) $cfg['user_token'], 'xoxp-'), 'SLACK_USER_TOKEN is a user token (xoxp-…)', 'Slack app → OAuth & Permissions → User OAuth Token.');
        $this->check(strlen((string) $cfg['signing_secret']) >= 16, 'SLACK_SIGNING_SECRET is set', 'Slack app → Basic Information → Signing Secret.');
        $me = [];
        try {
            $me = Destinations::slack()->getWebhookInfo();
            $this->check(true, 'Token works: member '.($me['user'] ?? '?').' ('.($me['user_id'] ?? '?').') in workspace '.($me['team'] ?? '?'));
        } catch (\Throwable $e) {
            $this->check(false, 'Token accepted by Slack (auth.test)', $e->getMessage());
        }
        if (! empty($cfg['client_token']) || ! empty($cfg['client_cookie'])) {
            $gateway = Destinations::slack();
            $this->check($gateway->usesClientSession(), 'Slack client token (xoxc-…) and cookie are both set', 'Save both from the dashboard (Connections → Slack), or leave both empty.');
            if ($gateway->usesClientSession()) {
                try {
                    $client = $gateway->clientAuthTest();
                    $this->check(($client['user_id'] ?? null) === ($me['user_id'] ?? null), 'Client session works and is the same member ('.($client['user_id'] ?? '?').')', 'The client token must belong to the member of the user token.');
                } catch (\Throwable $e) {
                    $this->check(false, 'Client session accepted by Slack (auth.test)', $e->getMessage().' — it may have expired: copy the token and cookie again.');
                }
            }
        } else {
            $this->line('  ! No Slack client session: messages carry the app attribution; some agents ignore them.');
        }
        $this->line('Slack app → Event Subscriptions (set manually):');
        $this->line("  Request URL          : {$base}/webhooks/slack");
        $this->line('  Subscribe to events on behalf of users: message.im');
    }

    private function telegramAccount(): void
    {
        $base = rtrim((string) config('bridge.telegram.account_url'), '/');
        try {
            $res = Http::withToken((string) config('bridge.telegram.sidecar_secret'))
                ->acceptJson()->timeout(10)->get($base.'/tg/accounts');
        } catch (\Throwable $e) {
            $this->check(false, 'baileys-service reachable', $e->getMessage().' — start it: npm start in baileys-service');

            return;
        }
        if (! $res->successful()) {
            $this->check(false, 'baileys-service answers /tg/accounts', 'HTTP '.$res->status().' — check BAILEYS_SECRET on both sides.');

            return;
        }
        $this->check(! ($res->json('disabled') ?? false), 'TG_API_ID / TG_API_HASH', 'Create an app on my.telegram.org → API development tools and put them in baileys-service/.env, then restart.');
        $active = TelegramAccount::query()->where('status', 'active')->count();
        $running = collect($res->json('accounts') ?? [])->where('connection', 'open')->count();
        $this->check(true, "Linked accounts: {$active} active (limit ".config('bridge.telegram.max_accounts')."), {$running} connected in baileys-service");
        if ($running < $active) {
            $this->line('  ! Some sessions are not loaded yet: php artisan bridge:telegram-reconnect');
        }
    }

    private function baileys(): void
    {
        try {
            $st = app(WhatsAppGateway::class)->status();
        } catch (\Throwable $e) {
            $this->check(false, 'baileys-service reachable at '.config('bridge.whatsapp.baileys_url'), $e->getMessage().' — start it: cd baileys-service && npm start');

            return;
        }
        $this->check(true, 'baileys-service reachable');
        $open = ($st['connection'] ?? '') === 'open';
        $this->check($open, 'Session linked (state: '.($st['connection'] ?? '?').')', 'Open Settings in the dashboard and scan the QR from the bridge phone (Linked devices).');
        if ($open) {
            $this->check(true, 'Bridge number: +'.($st['me']['number'] ?? '?'));
            $this->line('  ! Unofficial connection: use a dedicated number; it can be banned by WhatsApp.');
        }
    }

    private function get(callable $fn, string $provider): array
    {
        try {
            return (array) $fn()->json();
        } catch (ConnectionException) {
            return ['ok' => false, 'description' => "cannot reach {$provider}", 'error' => ['message' => "cannot reach {$provider}"]];
        }
    }

    private function check(bool $ok, string $label, string $hint = ''): void
    {
        if ($ok) {
            $this->line("  <fg=green>✓</> {$label}");

            return;
        }
        $this->failures++;
        $this->line("  <fg=red>✗</> {$label}".($hint ? " — {$hint}" : ''));
    }
}
