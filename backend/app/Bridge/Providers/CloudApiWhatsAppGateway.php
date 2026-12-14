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
 * REAL integration with the official WhatsApp Business Cloud API (Graph API).
 * Automated tests exercise this class against Http::fake() responses; live delivery
 * requires valid credentials in .env and has to be verified separately.
 */
class CloudApiWhatsAppGateway implements WhatsAppGateway
{
    public function __construct(private readonly array $config) {}

    private function base(): string
    {
        return rtrim($this->config['graph_url'], '/').'/'.$this->config['graph_version'];
    }

    private function http(): PendingRequest
    {
        return Http::withToken((string) $this->config['access_token'])->acceptJson()->timeout(20)->connectTimeout(5);
    }

    private function send(array $payload): string
    {
        $payload = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual'] + $payload;
        $res = $this->call(fn () => $this->http()->post($this->base().'/'.$this->config['phone_number_id'].'/messages', $payload));

        return (string) $res->json('messages.0.id');
    }

    private function call(callable $fn): Response
    {
        try {
            /** @var Response $res */
            $res = $fn();
        } catch (ConnectionException $e) {
            throw ProviderException::connection('whatsapp', 'Connection to WhatsApp failed');
        }
        if ($res->failed()) {
            throw ProviderException::fromWhatsApp($res->status(), $res->json());
        }

        return $res;
    }

    private function withContext(array $payload, ?string $contextMessageId): array
    {
        if ($contextMessageId) {
            $payload['context'] = ['message_id' => $contextMessageId];
        }

        return $payload;
    }

    public function sendText(string $to, string $body, ?string $contextMessageId = null): string
    {
        return $this->send($this->withContext([
            'to' => $to,
            'type' => 'text',
            'text' => ['body' => mb_substr($body, 0, 4096), 'preview_url' => false],
        ], $contextMessageId));
    }

    public function sendReaction(string $to, string $messageId, string $emoji, bool $fromMe = false): void
    {
        $this->send(['to' => $to, 'type' => 'reaction', 'reaction' => ['message_id' => $messageId, 'emoji' => $emoji]]);
    }

    public function sendMedia(string $to, string $type, string $mediaId, ?string $caption = null, ?string $filename = null, ?string $contextMessageId = null): string
    {
        $media = ['id' => $mediaId];
        if ($caption !== null && $caption !== '' && in_array($type, ['image', 'video', 'document'], true)) {
            $media['caption'] = mb_substr($caption, 0, 1024);
        }
        if ($filename && $type === 'document') {
            $media['filename'] = $filename;
        }

        return $this->send($this->withContext(['to' => $to, 'type' => $type, $type => $media], $contextMessageId));
    }

    public function sendLocation(string $to, float $lat, float $lng, ?string $name = null, ?string $address = null, ?string $contextMessageId = null): string
    {
        return $this->send($this->withContext([
            'to' => $to,
            'type' => 'location',
            'location' => array_filter(['latitude' => $lat, 'longitude' => $lng, 'name' => $name, 'address' => $address], fn ($v) => $v !== null),
        ], $contextMessageId));
    }

    public function sendTemplate(string $to, string $name, string $language, array $bodyParams = []): string
    {
        $template = ['name' => $name, 'language' => ['code' => $language]];
        if ($bodyParams) {
            $template['components'] = [[
                'type' => 'body',
                'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => (string) $p], $bodyParams),
            ]];
        }

        return $this->send(['to' => $to, 'type' => 'template', 'template' => $template]);
    }

    public function uploadMedia(DownloadedFile $file, string $mime): string
    {
        $res = $this->call(fn () => $this->http()
            ->attach('file', fopen($file->absolutePath(), 'r'), $file->filename ?? basename($file->path), ['Content-Type' => $mime])
            ->post($this->base().'/'.$this->config['phone_number_id'].'/media', [
                'messaging_product' => 'whatsapp',
                'type' => $mime,
            ]));

        return (string) $res->json('id');
    }

    public function typing(string $to): void
    {
        // The Cloud API only shows typing tied to marking a specific inbound message as read: not used here.
    }

    public function downloadMedia(string $mediaId): DownloadedFile
    {
        $meta = $this->call(fn () => $this->http()->get($this->base().'/'.$mediaId));
        $url = (string) $meta->json('url');
        $size = (int) $meta->json('file_size', 0);
        if ($size > $this->config['max_media_bytes'] * 7) { // documents can be up to 100MB
            throw new ProviderException('whatsapp', 'Media too large', 'media_too_large');
        }
        $bin = $this->call(fn () => $this->http()->timeout(60)->get($url));
        $disk = config('bridge.media_disk');
        $path = 'bridge-tmp/'.Str::uuid()->toString();
        Storage::disk($disk)->put($path, $bin->body());

        return new DownloadedFile($disk, $path, $meta->json('mime_type'), strlen($bin->body()));
    }
}
