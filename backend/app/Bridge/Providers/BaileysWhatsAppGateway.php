<?php

namespace App\Bridge\Providers;

use App\Bridge\Contracts\WhatsAppGateway;
use App\Bridge\Support\DownloadedFile;
use App\Bridge\Support\ProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * UNOFFICIAL WhatsApp Web integration through the local baileys-service (Node + Baileys).
 * Not endorsed by WhatsApp: it violates WhatsApp's Terms of Service and the number can be banned.
 * Automated tests exercise this class against Http::fake(); live delivery needs a scanned session.
 */
class BaileysWhatsAppGateway implements WhatsAppGateway
{
    public function __construct(private readonly array $config) {}

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) $this->config['baileys_url'], '/'))
            ->withToken((string) $this->config['baileys_secret'])->acceptJson()->timeout(60)->connectTimeout(5);
    }

    private function call(callable $fn): Response
    {
        try {
            /** @var Response $res */
            $res = $fn();
        } catch (ConnectionException) {
            throw ProviderException::connection('whatsapp', 'Connection to baileys-service failed');
        }
        if ($res->failed()) {
            $code = (string) $res->json('error.code', 'whatsapp_error');
            $status = $res->status();
            $mapped = match (true) {
                $code === 'not_connected' => 'provider_unavailable', // session not scanned / reconnecting
                $code === 'media_not_found' => 'media_unavailable',
                $status === 401 => 'auth_error',
                $status >= 500 => 'provider_unavailable',
                default => 'whatsapp_error',
            };
            $retryable = $mapped === 'provider_unavailable';

            throw new ProviderException('whatsapp', mb_substr((string) $res->json('error.message', 'baileys-service error'), 0, 300),
                $mapped, $retryable, $retryable ? 30 : null, $status);
        }

        return $res;
    }

    private function send(array $payload): string
    {
        return (string) $this->call(fn () => $this->http()->post('/send', $payload))->json('id');
    }

    public function sendText(string $to, string $body, ?string $contextMessageId = null): string
    {
        return $this->send(['to' => $to, 'type' => 'text', 'text' => mb_substr($body, 0, 65536), 'replyTo' => $contextMessageId]);
    }

    public function sendMedia(string $to, string $type, string $mediaId, ?string $caption = null, ?string $filename = null, ?string $contextMessageId = null): string
    {
        return $this->send(['to' => $to, 'type' => $type, 'mediaId' => $mediaId, 'caption' => $caption, 'filename' => $filename, 'replyTo' => $contextMessageId]);
    }

    public function sendLocation(string $to, float $lat, float $lng, ?string $name = null, ?string $address = null, ?string $contextMessageId = null): string
    {
        return $this->send(['to' => $to, 'type' => 'location', 'location' => compact('lat', 'lng', 'name', 'address'), 'replyTo' => $contextMessageId]);
    }

    public function sendReaction(string $to, string $messageId, string $emoji, bool $fromMe = false): void
    {
        $this->call(fn () => $this->http()->post('/react', ['to' => $to, 'id' => $messageId, 'emoji' => $emoji, 'fromMe' => $fromMe]));
    }

    public function sendTemplate(string $to, string $name, string $language, array $bodyParams = []): string
    {
        throw new ProviderException('whatsapp', 'Templates are a Cloud API feature', 'unsupported', false);
    }

    public function uploadMedia(DownloadedFile $file, string $mime): string
    {
        $res = $this->call(fn () => $this->http()
            ->withHeaders(['X-Filename' => rawurlencode($file->filename ?? basename($file->path))])
            ->withBody(fopen($file->absolutePath(), 'r'), $mime)
            ->post('/media'));

        return (string) $res->json('id');
    }

    public function downloadMedia(string $mediaId): DownloadedFile
    {
        $res = $this->call(fn () => $this->http()->accept('*/*')->get('/media/'.rawurlencode($mediaId)));
        $disk = config('bridge.media_disk');
        $path = 'bridge-tmp/'.Str::uuid()->toString();
        Storage::disk($disk)->put($path, $res->body());
        $filename = rawurldecode((string) $res->header('X-Filename')) ?: null;

        return new DownloadedFile($disk, $path, $res->header('Content-Type') ?: null, strlen($res->body()), $filename);
    }

    public function typing(string $to): void
    {
        $this->call(fn () => $this->http()->timeout(10)->post('/typing', ['to' => $to]));
    }

    /** Session state: connection (qr|open|reconnecting|logged_out|replaced|starting), qr, me{number,name}. */
    public function status(): array
    {
        return $this->call(fn () => $this->http()->timeout(10)->get('/status'))->json();
    }

    public function logout(): void
    {
        $this->call(fn () => $this->http()->timeout(20)->post('/logout'));
    }
}
