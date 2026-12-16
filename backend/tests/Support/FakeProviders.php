<?php

namespace Tests\Support;

use App\Bridge\Contracts\TelegramGateway;
use App\Bridge\Contracts\WhatsAppGateway;
use App\Bridge\Providers\SlackUserGateway;
use App\Bridge\Services\ConnectionManager;
use App\Enums\BotStatus;
use App\Models\TelegramAccount;
use App\Models\TelegramBot;
use App\Models\User;
use App\Models\WhatsappIdentity;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * MOCKED PROVIDERS for automated tests.
 *
 * The real gateway classes run unchanged; only the HTTP layer is faked with Http::fake(), so these tests
 * prove routing logic but NOT live delivery through Meta or Telegram.
 */
trait FakeProviders
{
    protected const BRIDGE_BOT_ID = 900000001;

    protected const TG_TOKEN = '900000001:AAFakeTokenForTestsOnly_abcdefghijklmnop';

    protected const APP_SECRET = 'test-app-secret';

    protected const BAILEYS_SECRET = '00000000000000000000000000000000';

    protected const TG_SECRET = 'test-telegram-secret';

    protected const PHONE_NUMBER_ID = '1234567890';

    /** username => telegram id, used to answer bot-to-bot sends addressed by @username */
    protected array $botDirectory = [];

    protected int $tgMessageSeq = 1000;

    protected int $waMessageSeq = 1;

    /** Per-call overrides: ['telegram' => fn(Request) => ?response, 'whatsapp' => ...] */
    protected array $providerOverrides = [];

    protected function setUpFakeProviders(): void
    {
        config([
            'bridge.whatsapp.driver' => 'cloud',
            'bridge.telegram.driver' => 'bot',
            'bridge.destinations' => ['telegram'],
            'bridge.signal.enabled' => false, // SignalDriverTest turns it on
            'bridge.whatsapp.phone_number_id' => self::PHONE_NUMBER_ID,
            'bridge.whatsapp.access_token' => 'fake-wa-token',
            'bridge.whatsapp.app_secret' => self::APP_SECRET,
            'bridge.whatsapp.verify_token' => 'verify-me',
            'bridge.whatsapp.business_number' => '15550001111',
            'bridge.telegram.bot_token' => self::TG_TOKEN,
            'bridge.telegram.bot_id' => self::BRIDGE_BOT_ID,
            'bridge.telegram.bot_username' => 'CentralBridgeBot',
            'bridge.telegram.webhook_secret' => self::TG_SECRET,
            'bridge.media_disk' => 'local',
        ]);
        Storage::fake('local');
        // ffmpeg is never run in tests: by default it "produces" nothing, so audio falls back to a file.
        Process::fake();

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'api.telegram.org')) {
                if (isset($this->providerOverrides['telegram']) && ($r = ($this->providerOverrides['telegram'])($request))) {
                    return $r;
                }

                return $this->fakeTelegram($request);
            }
            if (str_contains($url, 'graph.facebook.com') || str_contains($url, 'lookaside.fbsbx.com')) {
                if (isset($this->providerOverrides['whatsapp']) && ($r = ($this->providerOverrides['whatsapp'])($request))) {
                    return $r;
                }

                return $this->fakeWhatsApp($request);
            }

            if (str_contains($url, 'slack.test')) {
                if (isset($this->providerOverrides['slack']) && ($r = ($this->providerOverrides['slack'])($request))) {
                    return $r;
                }

                return $this->fakeSlack($request);
            }

            if (str_contains($url, 'baileys.test')) {
                if (isset($this->providerOverrides['baileys']) && ($r = ($this->providerOverrides['baileys'])($request))) {
                    return $r;
                }

                return $this->fakeBaileys($request);
            }

            if (isset($this->providerOverrides['other']) && ($r = ($this->providerOverrides['other'])($request))) {
                return $r; // e.g. signal-cli in SignalDriverTest
            }

            return Http::response('not faked', 500);
        });
    }

    private function fakeTelegram(Request $request)
    {
        $url = $request->url();
        if (str_contains($url, '/file/bot')) {
            return Http::response('TGFILEBYTES', 200, ['Content-Type' => 'image/jpeg']);
        }
        $method = Str::afterLast(parse_url($url, PHP_URL_PATH), '/');
        $data = $request->data();
        $chat = $data['chat_id'] ?? $this->multipartField($request, 'chat_id');
        if (is_numeric($chat)) {
            $chat = (int) $chat;
        }
        if (is_string($chat) && str_starts_with($chat, '@')) {
            $chat = $this->botDirectory[strtolower(substr($chat, 1))] ?? null;
            if ($chat === null) {
                return Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400);
            }
        }

        return match ($method) {
            'getFile' => Http::response(['ok' => true, 'result' => ['file_id' => $data['file_id'], 'file_path' => 'photos/file_1.jpg', 'file_size' => 11]]),
            'getChat' => Http::response(['ok' => true, 'result' => ['id' => (int) $chat, 'type' => 'private']]),
            'getMe' => Http::response(['ok' => true, 'result' => ['id' => 777, 'is_bot' => true, 'username' => 'TokenBot']]),
            default => Http::response(['ok' => true, 'result' => [
                'message_id' => ++$this->tgMessageSeq,
                'chat' => ['id' => (int) $chat, 'type' => 'private'],
                'date' => now()->timestamp,
            ]]),
        };
    }

    private function fakeBaileys(Request $request)
    {
        $path = parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $path === '/send' => Http::response(['id' => '3EB0OUT'.($this->waMessageSeq++)]),
            $path === '/media' => Http::response(['id' => (string) Str::uuid()]),
            $path === '/typing' => Http::response(['ok' => true, 'typing' => true]),
            $path === '/react' => Http::response(['ok' => true]),
            str_starts_with($path, '/media/') => Http::response('WAWEBBYTES', 200, ['Content-Type' => 'image/jpeg', 'X-Filename' => 'pic.jpg']),
            (bool) preg_match('#^/tg/accounts/\d+/send$#', $path) => $this->fakeAccountSend($request),
            (bool) preg_match('#^/tg/accounts/\d+/chat$#', $path) => $this->fakeAccountChat($request),
            (bool) preg_match('#^/tg/accounts/(\d+)/(status|login/\w+|connect|allow|logout)$#', $path, $m) => $this->fakeAccountControl((int) $m[1], $m[2], $request),
            $path === '/status' => Http::response(['connection' => 'open', 'qr' => null, 'me' => ['number' => '201099999999', 'name' => 'Bridge'], 'last_error' => null]),
            default => Http::response(['error' => ['code' => 'not_found', 'message' => 'Not found']], 404),
        };
    }

    /** What baileys-service answers about each account's login: account id => status payload. */
    protected array $accountStates = [];

    private function fakeAccountControl(int $id, string $op, Request $request)
    {
        return match ($op) {
            'status' => Http::response($this->accountStates[$id] ?? ['connection' => 'logged_out', 'me' => null]),
            'login/qr' => Http::response($this->accountStates[$id] = ['connection' => 'qr', 'qr_url' => 'tg://login?token=QRTOKEN'.$id]),
            'login/start' => Http::response(['ok' => true, 'via_app' => true] + ($this->accountStates[$id] = ['connection' => 'code_sent'])),
            'login/code', 'login/password' => Http::response($this->accountStates[$id] = [
                'connection' => 'open', 'session' => 'SESSION-'.$id, 'me' => ['id' => (string) (7770000 + $id), 'username' => 'person'.$id, 'name' => 'Person '.$id],
            ]),
            'connect' => Http::response(['connection' => 'open']),
            'allow', 'logout' => Http::response(['ok' => true]),
        };
    }

    /** All control calls made to baileys-service for Telegram accounts (path => decoded body). */
    protected function accountControlCalls(string $op): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => (bool) preg_match('#/tg/accounts/\d+/'.preg_quote($op, '#').'$#', (string) parse_url($r->url(), PHP_URL_PATH)))
            ->map(fn (Request $r) => ['url' => $r->url(), 'data' => $r->data()])->values()->all();
    }

    /** A user's own Telegram account, already logged in. */
    protected function linkedTelegramAccount(User $user, int $tgUserId = 0): TelegramAccount
    {
        return TelegramAccount::query()->create([
            'user_id' => $user->id, 'tg_user_id' => $tgUserId ?: 7000000 + $user->id, 'username' => 'person'.$user->id,
            'session' => 'SESSION-'.$user->id, 'status' => 'active', 'consented_at' => now(),
        ]);
    }

    private function fakeAccountChat(Request $request)
    {
        $name = strtolower(ltrim((string) $request->data()['chat'], '@'));
        if ($name === 'someperson') {
            return Http::response(['id' => 4242, 'type' => 'private', 'username' => 'SomePerson', 'is_bot' => false]);
        }
        if (! isset($this->botDirectory[$name])) {
            return Http::response(['error' => ['code' => 'chat_not_found', 'message' => 'Bad Request: chat not found']], 400);
        }

        return Http::response(['id' => $this->botDirectory[$name], 'type' => 'private', 'username' => $request->data()['chat'] === '@'.$name ? $name : ltrim((string) $request->data()['chat'], '@'), 'is_bot' => true]);
    }

    private function fakeAccountSend(Request $request)
    {
        $to = (string) $request->data()['to'];
        $id = str_starts_with($to, '@') ? ($this->botDirectory[strtolower(substr($to, 1))] ?? null) : (int) $to;
        if (! $id) {
            return Http::response(['error' => ['code' => 'chat_not_found', 'message' => 'Bad Request: chat not found']], 400);
        }

        return Http::response(['message_id' => ++$this->tgMessageSeq, 'date' => now()->timestamp, 'chat' => ['id' => $id, 'type' => 'private']]);
    }

    /* ------------------------------ Slack -------------------------------- */

    protected const SLACK_SIGNING_SECRET = 'test-slack-signing-secret';

    protected const SLACK_SELF = 'UBRIDGE01';

    /** Slack member id => users.info "user" object */
    protected array $slackUsers = [];

    protected int $slackTsSeq = 0;

    /** Destination driver "slack": a Slack member (user token) talks to a Slack bot / agent in a DM. */
    protected function useSlackDriver(): void
    {
        config([
            'bridge.destinations' => ['slack'],
            'bridge.slack.api_url' => 'https://slack.test/api',
            'bridge.slack.user_token' => 'xoxp-test-token',
            'bridge.slack.signing_secret' => self::SLACK_SIGNING_SECRET,
            'bridge.slack.user_id' => null,
            'bridge.slack.settle_seconds' => 0,
        ]);
        $this->app->forgetInstance(SlackUserGateway::class);
        $this->slackUsers = [
            self::SLACK_SELF => ['id' => self::SLACK_SELF, 'name' => 'personal-bridge', 'is_bot' => false, 'profile' => ['display_name' => 'personal bridge']],
            'U0TESTBOTS' => ['id' => 'U0TESTBOTS', 'name' => 'helperbot', 'real_name' => 'HelperBot', 'is_bot' => true, 'profile' => ['display_name' => 'HelperBot']],
            'U0HUMAN01' => ['id' => 'U0HUMAN01', 'name' => 'alicemo', 'is_bot' => false, 'profile' => ['display_name' => 'alicemo772001']],
        ];
        $this->app->forgetInstance(TelegramGateway::class);
    }

    private function fakeSlack(Request $request)
    {
        $url = $request->url();
        if (str_contains($url, 'files.slack.test/upload')) {
            return Http::response('OK - 10');
        }
        if (str_contains($url, 'files.slack.test/download')) {
            return Http::response('SLACKFILEBYTES', 200, ['Content-Type' => 'audio/ogg']);
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $data = $request->data() + $query;
        $ok = fn (array $body) => Http::response(['ok' => true] + $body);

        return match (Str::afterLast((string) parse_url($url, PHP_URL_PATH), '/')) {
            'auth.test' => $ok(['user_id' => self::SLACK_SELF, 'user' => 'personal-bridge', 'team' => 'Demo workspace', 'team_id' => 'T0TEAM']),
            'users.info' => isset($this->slackUsers[$data['user'] ?? '']) ? $ok(['user' => $this->slackUsers[$data['user']]]) : Http::response(['ok' => false, 'error' => 'user_not_found']),
            'users.list' => $ok(['members' => array_values($this->slackUsers), 'response_metadata' => ['next_cursor' => '']]),
            'bots.info' => $ok(['bot' => ['id' => $data['bot'], 'user_id' => 'U0TESTBOTS']]),
            'conversations.open' => isset($this->slackUsers[$data['users'] ?? '']) ? $ok(['channel' => ['id' => 'D'.$data['users']]]) : Http::response(['ok' => false, 'error' => 'user_not_found']),
            'chat.postMessage' => $ok(['channel' => $data['channel'], 'ts' => $this->nextSlackTs()]),
            'files.getUploadURLExternal' => $ok(['upload_url' => 'https://files.slack.test/upload/v1/abc', 'file_id' => 'F0UPLOAD1']),
            'files.completeUploadExternal' => $ok(['files' => [['id' => 'F0UPLOAD1']]]),
            'files.info' => $ok(['file' => ['id' => $data['file'], 'name' => 'reply.ogg', 'mimetype' => 'audio/ogg', 'size' => 14,
                'url_private_download' => 'https://files.slack.test/download/'.$data['file'].'/reply.ogg']]),
            default => Http::response(['ok' => false, 'error' => 'unknown_method']),
        };
    }

    protected function nextSlackTs(): string
    {
        return sprintf('%d.%06d', now()->timestamp, ++$this->slackTsSeq);
    }

    /** A message the Slack bot wrote in its DM with the bridge member (Events API "message.im" payload). */
    protected function slackBotMessage(string $text, array $extra = [], string $member = 'U0TESTBOTS'): array
    {
        return array_merge([
            'type' => 'message', 'channel' => 'D'.$member, 'channel_type' => 'im',
            'user' => $member, 'bot_id' => 'B'.substr($member, 1), 'text' => $text, 'ts' => $this->nextSlackTs(),
        ], $extra);
    }

    /** POSTs a signed Events API callback to /webhooks/slack. */
    protected function postSlackEvent(array $event, ?string $eventId = null, ?string $signature = null, ?int $timestamp = null, ?array $payload = null)
    {
        $body = json_encode($payload ?? ['type' => 'event_callback', 'team_id' => 'T0TEAM', 'event_id' => $eventId ?? 'Ev'.Str::random(10), 'event' => $event]);
        $timestamp ??= time();

        return $this->call('POST', '/webhooks/slack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SLACK_REQUEST_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_SLACK_SIGNATURE' => $signature ?? 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$body}", self::SLACK_SIGNING_SECRET),
        ], $body);
    }

    /** Slack Web API calls of one method, as decoded request data. */
    protected function slackCalls(string $method): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_contains($r->url(), 'slack.test/api/'.$method))
            ->map(fn (Request $r) => $r->data())->values()->all();
    }

    /** Telegram account mode: the owner talks to their bot from their own Telegram account (baileys-service). */
    protected function useTelegramAccountDriver(): void
    {
        config([
            'bridge.telegram.driver' => 'account',
            'bridge.destinations' => ['telegram', 'slack'],
            'bridge.telegram.account_url' => 'http://baileys.test',
            'bridge.telegram.sidecar_secret' => self::BAILEYS_SECRET,
        ]);
        $this->app->forgetInstance(TelegramGateway::class);
    }

    /** A bot reply as seen by a user's Telegram account, pushed (signed) by baileys-service. */
    protected function accountBotReply(int $botId, string $username, array $message, ?string $signature = null, int $accountId = 1)
    {
        $body = json_encode(['account_id' => $accountId, 'update_id' => 'u5550001:'.(++$this->tgMessageSeq), 'message' => array_merge([
            'message_id' => $this->tgMessageSeq,
            'from' => ['id' => $botId, 'is_bot' => true, 'first_name' => $username, 'username' => $username],
            'chat' => ['id' => $botId, 'type' => 'private', 'username' => $username],
            'date' => now()->timestamp,
        ], $message)]);

        return $this->call('POST', '/webhooks/telegram-user', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BRIDGE_SIGNATURE' => $signature ?? 'sha256='.hash_hmac('sha256', $body, self::BAILEYS_SECRET),
        ], $body);
    }

    /** A bot reacting to a message in its chat with the bridge account (Bot API message_reaction shape). */
    protected function accountBotReaction(int $botId, string $username, int $messageId, array $newReaction, array $oldReaction = [], int $accountId = 1)
    {
        $body = json_encode(['account_id' => $accountId, 'update_id' => 'r5550001:'.$messageId.':'.(++$this->updateSeq), 'message_reaction' => [
            'chat' => ['id' => $botId, 'type' => 'private', 'username' => $username],
            'message_id' => $messageId,
            'user' => ['id' => $botId, 'is_bot' => true, 'first_name' => $username, 'username' => $username],
            'date' => now()->timestamp,
            'old_reaction' => $oldReaction,
            'new_reaction' => $newReaction,
        ]]);

        return $this->call('POST', '/webhooks/telegram-user', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BRIDGE_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, self::BAILEYS_SECRET),
        ], $body);
    }

    /** All baileys-service /react calls, as decoded JSON bodies. */
    protected function baileysReactions(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_contains($r->url(), 'baileys.test/react'))
            ->map(fn (Request $r) => $r->data())->values()->all();
    }

    /** All Telegram-account sends, as decoded JSON bodies. */
    protected function accountSends(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => (bool) preg_match('#baileys\.test/tg/accounts/\d+/send$#', $r->url()))
            ->map(fn (Request $r) => $r->data())->values()->all();
    }

    /** Switch the bridge to the baileys (WhatsApp Web) driver for this test. */
    protected function useBaileysDriver(): void
    {
        config([
            'bridge.whatsapp.driver' => 'baileys',
            'bridge.whatsapp.baileys_url' => 'http://baileys.test',
            'bridge.whatsapp.baileys_secret' => self::BAILEYS_SECRET,
        ]);
        $this->app->forgetInstance(WhatsAppGateway::class);
    }

    protected function postBaileys(array $messages = [], array $statuses = [], ?string $signature = null)
    {
        $value = ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => 'baileys']];
        if ($messages) {
            $value['messages'] = $messages;
        }
        if ($statuses) {
            $value['statuses'] = $statuses;
        }
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'baileys', 'changes' => [['field' => 'messages', 'value' => $value]]]]]);

        return $this->call('POST', '/webhooks/baileys', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BRIDGE_SIGNATURE' => $signature ?? 'sha256='.hash_hmac('sha256', $body, self::BAILEYS_SECRET),
        ], $body);
    }

    /** All baileys-service /send calls, as decoded JSON bodies. */
    protected function baileysSends(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_contains($r->url(), 'baileys.test/send'))
            ->map(fn (Request $r) => $r->data())->values()->all();
    }

    private function fakeWhatsApp(Request $request)
    {
        $url = $request->url();
        if (str_contains($url, 'lookaside.fbsbx.com')) {
            return Http::response('WAMEDIABYTES', 200, ['Content-Type' => 'image/jpeg']);
        }
        if (str_ends_with($url, '/media')) {
            return Http::response(['id' => 'uploaded-media-'.Str::random(6)]);
        }
        if (str_ends_with($url, '/messages')) {
            return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.($this->waMessageSeq++)]]]);
        }

        // GET /{media-id}
        return Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1', 'mime_type' => 'image/jpeg', 'file_size' => 12, 'id' => 'x']);
    }

    /* --------------------------------------------------------------------- */

    /** A user with a live bridge. In Telegram account mode the bot is reached from the user's own account. */
    protected function bridgedUser(string $name, string $waId, int $botId, string $botUsername): array
    {
        $user = User::factory()->create(['name' => $name, 'transfer_consent_at' => now()]);
        $account = config('bridge.telegram.driver') === 'account' && config('bridge.destinations') !== ['slack']
            ? $this->linkedTelegramAccount($user) : null;
        $identity = WhatsappIdentity::query()->create([
            'user_id' => $user->id, 'phone_e164' => '+'.$waId, 'wa_id' => $waId,
            'verified_at' => now(), 'last_inbound_at' => now(),
        ]);
        $bot = TelegramBot::query()->create([
            'user_id' => $user->id, 'username' => $botUsername, 'telegram_id' => $botId, 'telegram_account_id' => $account?->id,
            'status' => BotStatus::Verified, 'verified_at' => now(), 'test_passed_at' => now(), 'verification_method' => $account ? 'user_account' : 'challenge',
        ]);
        $this->botDirectory[strtolower($botUsername)] = $botId;
        $conn = app(ConnectionManager::class)->activate($user, $bot);

        return compact('user', 'identity', 'bot', 'conn', 'account');
    }

    protected function waMessage(string $from, string $text, ?string $id = null, array $extra = []): array
    {
        return array_merge([
            'from' => $from,
            'id' => $id ?? 'wamid.IN'.Str::random(10),
            'timestamp' => (string) now()->timestamp,
            'type' => 'text',
            'text' => ['body' => $text],
        ], $extra);
    }

    protected function postWhatsApp(array $messages = [], array $statuses = [], ?string $signature = null)
    {
        $value = ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => self::PHONE_NUMBER_ID]];
        if ($messages) {
            $value['messages'] = $messages;
        }
        if ($statuses) {
            $value['statuses'] = $statuses;
        }
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA', 'changes' => [['field' => 'messages', 'value' => $value]]]]]);
        $sig = $signature ?? 'sha256='.hash_hmac('sha256', $body, self::APP_SECRET);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $body);
    }

    protected int $updateSeq = 5000;

    protected function botReply(int $botId, string $username, array $message, ?int $updateId = null, ?string $secret = null)
    {
        $update = [
            'update_id' => $updateId ?? ++$this->updateSeq,
            'message' => array_merge([
                'message_id' => ++$this->tgMessageSeq,
                'from' => ['id' => $botId, 'is_bot' => true, 'first_name' => $username, 'username' => $username],
                'chat' => ['id' => $botId, 'type' => 'private', 'username' => $username],
                'date' => now()->timestamp,
            ], $message),
        ];

        return $this->postJson('/webhooks/telegram', $update, ['X-Telegram-Bot-Api-Secret-Token' => $secret ?? self::TG_SECRET]);
    }

    /** All Telegram send* calls, as [method, chat_id, data]. */
    protected function telegramSends(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_contains($r->url(), 'api.telegram.org/bot') && preg_match('#/send\w+$#', $r->url()))
            ->map(fn (Request $r) => [Str::afterLast($r->url(), '/'), $this->resolvedChat((string) ($r->data()['chat_id'] ?? $this->multipartField($r, 'chat_id'))), $r->data()])
            ->values()->all();
    }

    /** All WhatsApp /messages sends, as decoded JSON bodies. */
    protected function whatsappSends(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/messages') && str_contains($r->url(), 'graph.facebook.com'))
            ->map(fn (Request $r) => $r->data())->values()->all();
    }

    /** Normalizes "@username" destinations to the bot id the fake Telegram resolves them to. */
    private function resolvedChat(string $chat): string
    {
        return str_starts_with($chat, '@') ? (string) ($this->botDirectory[strtolower(substr($chat, 1))] ?? $chat) : $chat;
    }

    private function multipartField(Request $r, string $name): ?string
    {
        foreach ($r->data() as $part) {
            if (is_array($part) && ($part['name'] ?? null) === $name) {
                return (string) $part['contents'];
            }
        }

        return null;
    }
}
