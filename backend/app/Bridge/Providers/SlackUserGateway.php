<?php

namespace App\Bridge\Providers;

use App\Bridge\Contracts\TelegramGateway;
use App\Bridge\Messages\SlackFormatter;
use App\Bridge\Support\DownloadedFile;
use App\Bridge\Support\ProviderException;
use App\Bridge\Support\SlackIds;
use App\Enums\BotStatus;
use App\Models\SystemSetting;
use App\Models\TelegramBot;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Destination driver "slack": a Slack workspace member (user token, xoxp-) writes to a Slack bot or AI agent in
 * a DM, exactly like a person typing in Slack. It implements the destination contract the router already uses,
 * so destination ids are Slack ids encoded as integers (SlackIds) and responses mimic Bot API Message objects:
 *  - chat id / bot id: the destination bot's member id (U…), base36-encoded;
 *  - message_id: the Slack message ts without its dot.
 * Automated tests run this class against Http::fake(); live use needs a real workspace and token.
 *
 * Messages posted through the Web API with an app token carry the app's attribution, and some agents never
 * receive or ignore them. When a Slack client session is configured (client_token xoxc- + the "d" and "dbd"
 * cookies of the same member), messages and files are POSTED with it instead, exactly like the Slack app does; everything else
 * (lookups, DMs, downloads, events) keeps using the user token.
 */
class SlackUserGateway implements TelegramGateway
{
    public function __construct(private readonly array $config, private readonly SlackFormatter $formatter = new SlackFormatter) {}

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) $this->config['api_url'], '/'))
            ->withToken((string) $this->config['user_token'])->acceptJson()->timeout(30)->connectTimeout(5);
    }

    /** True when a Slack client session (xoxc- token + session cookies) is configured for posting. */
    public function usesClientSession(): bool
    {
        return str_starts_with((string) ($this->config['client_token'] ?? ''), 'xoxc-') && (string) ($this->config['client_cookie'] ?? '') !== '';
    }

    /** The Slack client sends its token in the form body and its session cookies in the Cookie header. */
    private function clientPost(string $method, array $params): Response
    {
        // The session needs the "d" cookie AND Slack's device cookie "dbd"; "d" alone is answered with HTTP 403.
        // client_cookie holds the whole Cookie header the browser sends (e.g. "d=xoxd-…; dbd=v1-signed-…"), used
        // verbatim; a bare "d" value is still accepted for backward compatibility.
        $cookie = trim((string) $this->config['client_cookie']);
        if (! str_contains($cookie, '=')) {
            $cookie = 'd='.$cookie;
        }
        $params = array_map(fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $params);

        return Http::baseUrl(rtrim((string) $this->config['api_url'], '/'))
            // Without the web client's Origin, Slack answers a cookie session with a bare HTTP 403.
            ->withHeaders(['Cookie' => $cookie, 'Origin' => 'https://app.slack.com'])
            ->withUserAgent('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36')
            ->acceptJson()->timeout(30)->connectTimeout(5)
            ->asForm()->post('/'.$method, ['token' => (string) $this->config['client_token']] + $params);
    }

    /** Runs a Web API call. Slack answers HTTP 200 with ok=false for most errors. */
    private function api(string $method, array $params = [], bool $form = false, bool $get = false, bool $post = false): array
    {
        try {
            /** @var Response $res */
            $res = match (true) {
                $post && $this->usesClientSession() => $this->clientPost($method, $params),
                $get => $this->http()->get('/'.$method, $params),
                $form => $this->http()->asForm()->post('/'.$method, $params),
                default => $this->http()->asJson()->post('/'.$method, $params),
            };
        } catch (ConnectionException) {
            throw ProviderException::connection('slack', 'Connection to Slack failed');
        }
        $body = $res->json() ?? [];
        if ($res->successful() && ($body['ok'] ?? false)) {
            return $body;
        }
        $error = (string) ($body['error'] ?? 'http_'.$res->status());
        $code = match (true) {
            $res->status() === 429 || $error === 'ratelimited' => 'rate_limited',
            in_array($error, ['channel_not_found', 'user_not_found', 'bot_not_found', 'users_not_found', 'cannot_dm_bot'], true) => 'chat_not_found',
            in_array($error, ['not_authed', 'invalid_auth', 'token_revoked', 'token_expired', 'account_inactive', 'missing_scope', 'not_allowed_token_type', 'not_in_channel', 'restricted_action', 'is_archived'], true) => 'forbidden',
            in_array($error, ['file_not_found', 'file_deleted'], true) => 'media_unavailable',
            $res->status() >= 500 || in_array($error, ['internal_error', 'fatal_error', 'service_unavailable', 'request_timeout'], true) => 'provider_unavailable',
            default => 'slack_error',
        };
        $retryable = in_array($code, ['rate_limited', 'provider_unavailable'], true);
        $retryAfter = $res->header('Retry-After') !== '' ? (int) $res->header('Retry-After') : ($retryable ? 30 : null);

        throw new ProviderException('slack', "Slack {$method}: {$error}", $code, $retryable, $retryAfter, $res->status());
    }

    /* --------------------------------------------------------------------- */

    public function sendMessage(int|string $chatId, string $text, ?int $replyTo = null): array
    {
        $member = $this->memberId($chatId);
        $channel = $this->dmChannel($member);
        $res = $this->api('chat.postMessage', [
            'channel' => $channel,
            'text' => $this->mentionedText($member, $text),
            'unfurl_links' => false,
            ...$this->threadParams($channel),
        ], post: true);

        return $this->message($chatId, (string) $res['ts']);
    }

    public function sendMedia(int|string $chatId, string $kind, DownloadedFile $file, ?string $caption = null, ?int $replyTo = null): array
    {
        $member = $this->memberId($chatId);
        $channel = $this->dmChannel($member);
        $thread = $this->threadParams($channel);
        $name = $file->filename ?: $this->defaultFilename($kind, $file->mime);
        $size = filesize($file->absolutePath()) ?: (int) $file->size;

        $ticket = $this->api('files.getUploadURLExternal', ['filename' => $name, 'length' => $size], form: true, post: true);
        try {
            $up = Http::timeout(120)->withBody(fopen($file->absolutePath(), 'r'), $file->mime ?? 'application/octet-stream')
                ->post((string) $ticket['upload_url']);
        } catch (ConnectionException) {
            throw ProviderException::connection('slack', 'Upload to Slack failed');
        }
        if ($up->failed()) {
            throw new ProviderException('slack', 'Slack upload failed', $up->status() >= 500 ? 'provider_unavailable' : 'slack_error', $up->status() >= 500, 30, $up->status());
        }
        $this->api('files.completeUploadExternal', [
            'files' => json_encode([['id' => $ticket['file_id'], 'title' => $name]]),
            'channel_id' => $channel,
            ...$thread,
            'initial_comment' => $this->mentionedText($member, $caption ?? ''),
        ], form: true, post: true);

        // The share's message ts is not returned synchronously; a time-based id keeps mappings unique.
        return $this->message($chatId, sprintf('%.6f', microtime(true)));
    }

    public function sendLocation(int|string $chatId, float $lat, float $lng, ?string $title = null, ?string $address = null, ?int $replyTo = null): array
    {
        $text = trim('📍 '.($title ? $title."\n" : '').($address ? $address."\n" : '')."https://maps.google.com/?q={$lat},{$lng}");

        return $this->sendMessage($chatId, $text, $replyTo);
    }

    /** Resolves a member id (U…) or a name (@helperbot, "HelperBot") to {id, is_bot, username}. */
    public function getChat(int|string $chatId): array
    {
        $user = is_int($chatId) ? $this->userInfo(SlackIds::intToMember($chatId)) : $this->findUser((string) $chatId);
        if (! $user || ($user['deleted'] ?? false)) {
            throw new ProviderException('slack', 'Slack member not found', 'chat_not_found');
        }

        return [
            'id' => SlackIds::memberToInt((string) $user['id']),
            'slack_id' => (string) $user['id'],
            'type' => 'private',
            'is_bot' => (bool) ($user['is_bot'] ?? false) || (string) $user['id'] === 'USLACKBOT',
            'username' => (string) ($user['name'] ?? $user['id']),
            'first_name' => (string) ($user['profile']['display_name'] ?? '') ?: (string) ($user['real_name'] ?? $user['name'] ?? ''),
        ];
    }

    public function getMeWithToken(string $token): array
    {
        throw new ProviderException('slack', 'Token verification is not used with Slack', 'unsupported');
    }

    public function downloadFile(string $fileId): DownloadedFile
    {
        $file = $this->api('files.info', ['file' => $fileId], get: true)['file'] ?? [];
        $url = $file['url_private_download'] ?? $file['url_private'] ?? null;
        if (! $url) {
            throw new ProviderException('slack', 'Slack file has no download URL', 'media_unavailable');
        }
        if ((int) ($file['size'] ?? 0) > (int) $this->config['max_download_bytes']) {
            throw new ProviderException('slack', 'Slack file too large', 'media_too_large');
        }
        try {
            $res = Http::withToken((string) $this->config['user_token'])->timeout(120)->get($url);
        } catch (ConnectionException) {
            throw ProviderException::connection('slack', 'Slack file download failed');
        }
        if ($res->failed() || str_starts_with((string) $res->header('Content-Type'), 'text/html')) {
            throw new ProviderException('slack', 'Slack file download failed', $res->status() >= 500 ? 'provider_unavailable' : 'media_unavailable', $res->status() >= 500, 30, $res->status());
        }
        $disk = config('bridge.media_disk');
        $path = 'bridge-tmp/'.Str::uuid()->toString();
        Storage::disk($disk)->put($path, $res->body());

        return new DownloadedFile($disk, $path, $file['mimetype'] ?? ($res->header('Content-Type') ?: null), strlen($res->body()), $file['name'] ?? null);
    }

    public function setWebhook(string $url, string $secret): array
    {
        return ['ok' => true, 'note' => 'Not used: set the Events API Request URL in the Slack app settings'];
    }

    public function getWebhookInfo(): array
    {
        return $this->api('auth.test');
    }

    /** auth.test through the client session, to check it is alive and belongs to the same member. */
    public function clientAuthTest(): array
    {
        return $this->api('auth.test', post: true);
    }

    /* --------------------------------------------------------------------- */

    /** The bridge member's own id; its messages must never be routed back. */
    public function selfId(): string
    {
        if ($id = (string) ($this->config['user_id'] ?? '')) {
            return $id;
        }

        return Cache::remember('slack:self', now()->addDay(), fn () => (string) $this->api('auth.test')['user_id']);
    }

    public function userInfo(string $memberId): ?array
    {
        return Cache::remember("slack:user:{$memberId}", now()->addHour(), function () use ($memberId) {
            try {
                return $this->api('users.info', ['user' => $memberId], get: true)['user'] ?? null;
            } catch (ProviderException $e) {
                if ($e->errorCode === 'chat_not_found') {
                    return null;
                }
                throw $e;
            }
        });
    }

    /** Member id of the bot user behind a bot_id (B…), for messages that carry no "user". */
    public function botUserId(string $botId): ?string
    {
        return Cache::remember("slack:bot:{$botId}", now()->addDay(), function () use ($botId) {
            try {
                return $this->api('bots.info', ['bot' => $botId], get: true)['bot']['user_id'] ?? null;
            } catch (ProviderException $e) {
                if ($e->errorCode === 'chat_not_found') {
                    return null;
                }
                throw $e;
            }
        });
    }

    public function ownsDm(string $member, string $channel): bool
    {
        return $this->dmChannel($member) === $channel;
    }

    private function threadKey(string $channel): string
    {
        return 'slack.chat.'.$this->selfId().'.'.$channel;
    }

    /** Only an explicit mention by the linked human in the destination DM selects a chat. */
    public function selectChat(string $channel, string $thread, string $text, string $ts): void
    {
        if ($channel === ($this->config['pinned_thread_channel_id'] ?? null)
            || ! preg_match('/^\d{9,11}\.\d{6}$/D', $thread)
            || ! preg_match('/^\d{9,11}\.\d{6}$/D', $ts)
            || ! preg_match('/^\s*<@([UW][A-Z0-9]{6,11})>/', $text, $match)) {
            return;
        }

        $member = $match[1];
        if (! TelegramBot::query()->inSpace('slack')->where('telegram_id', SlackIds::memberToInt($member))
            ->where('status', BotStatus::Verified)->exists() || $this->dmChannel($member) !== $channel) {
            return;
        }

        $key = $this->threadKey($channel);
        Cache::lock($key, 10)->block(5, function () use ($key, $thread, $ts) {
            $previous = SystemSetting::query()->where('key', $key)->first()?->value;
            if (($previous['selected_at'] ?? 0) < SlackIds::tsToInt($ts)) {
                SystemSetting::put($key, ['thread' => $thread, 'selected_at' => SlackIds::tsToInt($ts)]);
            }
        });
    }

    private function threadParams(string $channel): array
    {
        if ($channel === ($this->config['pinned_thread_channel_id'] ?? null)) {
            $thread = trim((string) ($this->config['pinned_thread_ts'] ?? ''));
            if (! preg_match('/^\d{9,11}\.\d{6}$/D', $thread)) {
                throw new ProviderException('slack', 'Invalid Slack thread timestamp', 'invalid_thread');
            }
        } else {
            $thread = SystemSetting::get($this->threadKey($channel))['thread'] ?? null;
        }

        return $thread ? ['thread_ts' => $thread] : [];
    }

    private function mentionedText(string $member, string $text): string
    {
        $mention = "<@{$member}>";
        $text = ltrim($text);
        if (str_starts_with($text, $mention)) {
            $text = ltrim(substr($text, strlen($mention)));
        }

        return $text === '' ? $mention : mb_substr($mention.' '.$this->formatter->toSlack($text), 0, 39000);
    }

    private function memberId(int|string $chatId): string
    {
        return is_int($chatId) || ctype_digit((string) $chatId)
            ? SlackIds::intToMember((int) $chatId)
            : ($this->findUser((string) $chatId)['id'] ?? throw new ProviderException('slack', 'Slack member not found', 'chat_not_found'));
    }

    private function dmChannel(string $member): string
    {
        return Cache::remember('slack:dm:'.($this->config['team_id'] ?? '').':'.$this->selfId().":{$member}", now()->addDay(),
            fn () => (string) $this->api('conversations.open', ['users' => $member, 'return_im' => true])['channel']['id']);
    }

    private function findUser(string $nameOrId): ?array
    {
        $needle = ltrim(trim($nameOrId), '@');
        if (SlackIds::isMemberId($needle)) {
            return $this->userInfo(strtoupper($needle));
        }
        $needle = mb_strtolower($needle);
        $cursor = null;
        $match = null;
        for ($page = 0; $page < 50; $page++) {
            $res = $this->api('users.list', array_filter(['limit' => 200, 'cursor' => $cursor]), get: true);
            foreach ($res['members'] ?? [] as $m) {
                if ($m['deleted'] ?? false) {
                    continue;
                }
                $names = array_map('mb_strtolower', array_filter([
                    $m['name'] ?? null, $m['real_name'] ?? null, $m['profile']['display_name'] ?? null, $m['profile']['real_name'] ?? null,
                ]));
                if (in_array($needle, $names, true)) {
                    // Prefer bots: an agent and a person can share a display name.
                    if ($m['is_bot'] ?? false) {
                        return $m;
                    }
                    $match ??= $m;
                }
            }
            $cursor = $res['response_metadata']['next_cursor'] ?? null;
            if (! $cursor) {
                break;
            }
        }

        return $match;
    }

    private function message(int|string $chatId, string $ts): array
    {
        $id = is_int($chatId) || ctype_digit((string) $chatId) ? (int) $chatId : $this->getChat($chatId)['id'];

        return ['message_id' => SlackIds::tsToInt($ts), 'date' => (int) $ts, 'chat' => ['id' => $id, 'type' => 'private']];
    }

    private function defaultFilename(string $kind, ?string $mime): string
    {
        $ext = match (true) {
            str_contains((string) $mime, 'ogg') => 'ogg',
            str_contains((string) $mime, 'mpeg') => 'mp3',
            str_contains((string) $mime, 'mp4') => 'mp4',
            str_contains((string) $mime, 'png') => 'png',
            str_contains((string) $mime, 'webp') => 'webp',
            str_starts_with((string) $mime, 'image/') => 'jpg',
            default => 'bin',
        };

        return ($kind === 'voice' ? 'voice' : $kind).'.'.$ext;
    }
}
