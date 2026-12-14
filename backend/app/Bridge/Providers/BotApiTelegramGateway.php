<?php

namespace App\Bridge\Providers;

use App\Bridge\Contracts\TelegramGateway;
use App\Bridge\Support\DownloadedFile;
use App\Bridge\Support\ProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * REAL integration with the official Telegram Bot API, acting as the centralized bridge bot.
 * Destination bots are reached through Bot-to-Bot Communication (Bot API 10.0+), which must be
 * enabled in @BotFather for BOTH the bridge bot and the destination bot.
 */
class BotApiTelegramGateway implements TelegramGateway
{
    private const MEDIA_FIELD = [
        'photo' => 'photo', 'video' => 'video', 'voice' => 'voice',
        'audio' => 'audio', 'document' => 'document', 'sticker' => 'sticker',
    ];

    public function __construct(private readonly array $config) {}

    private function url(string $method, ?string $token = null): string
    {
        return rtrim($this->config['api_url'], '/').'/bot'.($token ?? $this->config['bot_token']).'/'.$method;
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->timeout(30)->connectTimeout(5);
    }

    private function call(callable $fn): array
    {
        try {
            /** @var Response $res */
            $res = $fn();
        } catch (ConnectionException) {
            throw ProviderException::connection('telegram', 'Connection to Telegram failed');
        }
        $body = $res->json();
        if ($res->failed() || ! ($body['ok'] ?? false)) {
            throw ProviderException::fromTelegram($res->status() ?: 500, is_array($body) ? $body : null);
        }

        return $body['result'] ?? [];
    }

    private function withReply(array $params, ?int $replyTo): array
    {
        if ($replyTo) {
            $params['reply_parameters'] = json_encode(['message_id' => $replyTo, 'allow_sending_without_reply' => true]);
        }

        return $params;
    }

    public function sendMessage(int|string $chatId, string $text, ?int $replyTo = null): array
    {
        return $this->call(fn () => $this->http()->asForm()->post($this->url('sendMessage'), $this->withReply([
            'chat_id' => $chatId,
            'text' => mb_substr($text, 0, 4096),
            'link_preview_options' => json_encode(['is_disabled' => true]),
        ], $replyTo)));
    }

    public function sendMedia(int|string $chatId, string $kind, DownloadedFile $file, ?string $caption = null, ?int $replyTo = null): array
    {
        $field = self::MEDIA_FIELD[$kind] ?? 'document';
        $method = 'send'.ucfirst($field);
        $params = ['chat_id' => (string) $chatId];
        if ($caption !== null && $caption !== '' && $kind !== 'sticker') {
            $params['caption'] = mb_substr($caption, 0, 1024);
        }
        $params = array_map('strval', $this->withReply($params, $replyTo));

        return $this->call(fn () => $this->http()->timeout(120)
            ->attach($field, fopen($file->absolutePath(), 'r'), $file->filename ?? ($field.'.'.$this->ext($file->mime)))
            ->post($this->url($method), $params));
    }

    public function sendLocation(int|string $chatId, float $lat, float $lng, ?string $title = null, ?string $address = null, ?int $replyTo = null): array
    {
        if ($title && $address) {
            return $this->call(fn () => $this->http()->asForm()->post($this->url('sendVenue'), $this->withReply([
                'chat_id' => $chatId, 'latitude' => $lat, 'longitude' => $lng, 'title' => $title, 'address' => $address,
            ], $replyTo)));
        }

        return $this->call(fn () => $this->http()->asForm()->post($this->url('sendLocation'), $this->withReply([
            'chat_id' => $chatId, 'latitude' => $lat, 'longitude' => $lng,
        ], $replyTo)));
    }

    public function getChat(int|string $chatId): array
    {
        return $this->call(fn () => $this->http()->asForm()->post($this->url('getChat'), ['chat_id' => $chatId]));
    }

    public function getMeWithToken(string $token): array
    {
        if (! preg_match('/^\d+:[A-Za-z0-9_-]{30,}$/', $token)) {
            throw new ProviderException('telegram', 'Invalid token format', 'invalid_token');
        }

        return $this->call(fn () => $this->http()->post($this->url('getMe', $token)));
    }

    public function downloadFile(string $fileId): DownloadedFile
    {
        $file = $this->call(fn () => $this->http()->asForm()->post($this->url('getFile'), ['file_id' => $fileId]));
        if (($file['file_size'] ?? 0) > $this->config['max_download_bytes'] || empty($file['file_path'])) {
            throw new ProviderException('telegram', 'File too large for Bot API download (20 MB limit)', 'media_too_large');
        }
        $url = rtrim($this->config['api_url'], '/').'/file/bot'.$this->config['bot_token'].'/'.$file['file_path'];
        try {
            $res = $this->http()->timeout(120)->get($url);
        } catch (ConnectionException) {
            throw ProviderException::connection('telegram', 'Connection to Telegram failed');
        }
        if ($res->failed()) {
            throw ProviderException::fromTelegram($res->status(), null);
        }
        $disk = config('bridge.media_disk');
        $path = 'bridge-tmp/'.Str::uuid()->toString();
        Storage::disk($disk)->put($path, $res->body());

        return new DownloadedFile($disk, $path, $res->header('Content-Type') ?: null, strlen($res->body()), basename($file['file_path']));
    }

    public function setWebhook(string $url, string $secret): array
    {
        return ['ok' => $this->call(fn () => $this->http()->asForm()->post($this->url('setWebhook'), [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => json_encode(['message', 'message_reaction']),
            'drop_pending_updates' => 'false',
        ]))];
    }

    public function getWebhookInfo(): array
    {
        return $this->call(fn () => $this->http()->get($this->url('getWebhookInfo')));
    }

    private function ext(?string $mime): string
    {
        return match (strtok((string) $mime, ';')) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
            'video/mp4' => 'mp4', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4', 'audio/aac' => 'm4a',
            'application/pdf' => 'pdf',
            default => 'bin',
        };
    }
}
