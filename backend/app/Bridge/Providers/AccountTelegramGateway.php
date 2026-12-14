<?php

namespace App\Bridge\Providers;

use App\Bridge\Contracts\TelegramGateway;
use App\Bridge\Support\DownloadedFile;
use App\Bridge\Support\ProviderException;
use App\Models\TelegramAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Telegram through ONE user's own Telegram account (MTProto) run by baileys-service: talks to any bot like a
 * person, without Bot-to-Bot mode or the bot owner's cooperation. Responses mimic Bot API Message objects.
 * baileys-service keeps sessions in memory only: when it lost this account (restart), the encrypted session is
 * sent again and the call retried once.
 * Automated tests exercise this class against Http::fake(); live use needs a logged-in account.
 */
class AccountTelegramGateway implements TelegramGateway
{
    public function __construct(private readonly array $config, private readonly TelegramAccount $account) {}

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) $this->config['account_url'], '/').'/tg/accounts/'.$this->account->id)
            ->withToken((string) $this->config['sidecar_secret'])->acceptJson()->timeout(90)->connectTimeout(5);
    }

    private function call(callable $fn, bool $reconnect = true): Response
    {
        try {
            /** @var Response $res */
            $res = $fn();
        } catch (ConnectionException) {
            throw ProviderException::connection('telegram', 'Connection to baileys-service failed');
        }
        if ($reconnect && $res->status() === 404 && $res->json('error.code') === 'unknown_account' && $this->account->isActive()) {
            $this->connect();

            return $this->call($fn, false);
        }
        if ($res->failed()) {
            $code = (string) $res->json('error.code', 'telegram_error');
            $mapped = match ($code) {
                'not_connected', 'unknown_account' => 'provider_unavailable',
                'session_revoked' => 'forbidden',
                'rate_limited' => 'rate_limited',
                'chat_not_found' => 'chat_not_found',
                'forbidden' => 'forbidden',
                'media_not_found' => 'media_unavailable',
                'bad_code', 'bad_password', 'bad_phone', 'no_account', 'bad_state', 'disabled' => $code,
                default => $res->status() >= 500 ? 'provider_unavailable' : 'telegram_error',
            };
            $retryable = in_array($mapped, ['provider_unavailable', 'rate_limited'], true);
            $retryAfter = $res->json('error.retry_after') ? (int) $res->json('error.retry_after') : ($retryable ? 30 : null);

            throw new ProviderException('telegram', mb_substr((string) $res->json('error.message', 'Telegram account error'), 0, 300),
                $mapped, $retryable, $retryAfter, $res->status());
        }

        return $res;
    }

    private function send(array $payload): array
    {
        return $this->call(fn () => $this->http()->post('/send', $payload))->json();
    }

    public function sendMessage(int|string $chatId, string $text, ?int $replyTo = null): array
    {
        return $this->send(['to' => (string) $chatId, 'type' => 'text', 'text' => mb_substr($text, 0, 4096), 'replyTo' => $replyTo]);
    }

    public function sendMedia(int|string $chatId, string $kind, DownloadedFile $file, ?string $caption = null, ?int $replyTo = null): array
    {
        $mediaId = (string) $this->call(fn () => $this->http()
            ->withHeaders(['X-Filename' => rawurlencode($file->filename ?? basename($file->path))])
            ->withBody(fopen($file->absolutePath(), 'r'), $file->mime ?? 'application/octet-stream')
            ->post($this->mediaUrl()))->json('id');

        return $this->send(['to' => (string) $chatId, 'type' => $kind, 'mediaId' => $mediaId,
            'caption' => $caption !== null ? mb_substr($caption, 0, 1024) : null, 'replyTo' => $replyTo]);
    }

    public function sendLocation(int|string $chatId, float $lat, float $lng, ?string $title = null, ?string $address = null, ?int $replyTo = null): array
    {
        return $this->send(['to' => (string) $chatId, 'type' => 'location', 'lat' => $lat, 'lng' => $lng, 'replyTo' => $replyTo]);
    }

    public function getChat(int|string $chatId): array
    {
        return $this->call(fn () => $this->http()->timeout(20)->post('/chat', ['chat' => (string) $chatId]))->json();
    }

    public function getMeWithToken(string $token): array
    {
        throw new ProviderException('telegram', 'Token verification is not used with a Telegram account', 'unsupported');
    }

    public function downloadFile(string $fileId): DownloadedFile
    {
        $res = $this->call(fn () => $this->http()->accept('*/*')->get($this->mediaUrl().'/'.rawurlencode($fileId)));
        $disk = config('bridge.media_disk');
        $path = 'bridge-tmp/'.Str::uuid()->toString();
        Storage::disk($disk)->put($path, $res->body());

        return new DownloadedFile($disk, $path, $res->header('Content-Type') ?: null, strlen($res->body()),
            rawurldecode((string) $res->header('X-Filename')) ?: null);
    }

    public function setWebhook(string $url, string $secret): array
    {
        return ['ok' => true, 'note' => 'Not used: replies are pushed by baileys-service'];
    }

    public function getWebhookInfo(): array
    {
        return array_diff_key($this->status(), ['session' => true]);
    }

    /** Media are stored by baileys-service outside of the account routes. */
    private function mediaUrl(): string
    {
        return rtrim((string) $this->config['account_url'], '/').'/media';
    }

    /**
     * connection: disabled|logged_out|qr|code_sent|password_needed|open|revoked; me{id,username,name};
     * qr_url while a QR login waits; session once logged in (stored encrypted by Laravel, never logged).
     */
    public function status(): array
    {
        return $this->call(fn () => $this->http()->timeout(10)->get('/status'), false)->json();
    }

    /** @param  string  $step  qr|start|code|password */
    public function login(string $step, array $data = []): array
    {
        return $this->call(fn () => $this->http()->timeout(60)->post('/login/'.$step, $data), false)->json();
    }

    /** Hands the stored session and the bot allowlist to baileys-service (after a restart, or a new login). */
    public function connect(): array
    {
        return $this->call(fn () => $this->http()->timeout(60)->post('/connect', [
            'session' => $this->account->session,
            'allowed_bot_ids' => $this->account->allowedBotIds(),
        ]), false)->json();
    }

    /** Only messages from these bots reach Laravel; people, groups and other bots are dropped by the service. */
    public function allow(array $botIds): void
    {
        $this->call(fn () => $this->http()->timeout(10)->post('/allow', ['allowed_bot_ids' => array_values($botIds)]));
    }

    /** Ends the session at Telegram (auth.LogOut): it disappears from the user's Devices list. */
    public function logout(): void
    {
        // After a restart the service no longer holds the session: hand it over first, then log it out.
        $this->call(fn () => $this->http()->timeout(30)->post('/logout'));
    }
}
