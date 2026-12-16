<?php

namespace App\Bridge\Providers;

use App\Bridge\Contracts\TelegramGateway;
use App\Bridge\Support\DownloadedFile;
use App\Bridge\Support\ProviderException;
use App\Bridge\Support\SignalIds;
use App\Models\SignalAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Destination driver "signal": ONE user's own Signal account (a linked device of the signal-cli daemon) writes
 * to the destination like a person. Talks JSON-RPC to `signal-cli daemon --http` in multi-account mode
 * (POST /api/v1/rpc, the account named in every call). Responses mimic Bot API Message objects:
 *  - chat id / bot id: the destination's ACI, hashed to an integer (SignalIds);
 *  - message_id: Signal's own message id, the sent timestamp in milliseconds.
 * Replies arrive through bridge:signal-listen. Tests run against Http::fake(); live use needs a linked account.
 */
class SignalGateway implements TelegramGateway
{
    private const KEEP_IDS_DAYS = 60;

    public function __construct(private readonly array $config, private readonly SignalAccount $account) {}

    public function sendMessage(int|string $chatId, string $text, ?int $replyTo = null): array
    {
        return $this->send((string) $chatId, ['message' => $text], $replyTo);
    }

    public function sendMedia(int|string $chatId, string $kind, DownloadedFile $file, ?string $caption = null, ?int $replyTo = null): array
    {
        if ($file->size > (int) $this->config['max_attachment_bytes']) {
            return $this->sendMessage($chatId, trim(($caption ?? '')."\n(".($file->filename ?: $kind).': too large to send on Signal)'), $replyTo);
        }
        $mime = $file->mime ?: 'application/octet-stream';
        $name = str_replace([';', ',', '/', '\\'], '_', $file->filename ?: $kind.'.'.(Str::after($mime, '/') ?: 'bin'));
        $dataUri = 'data:'.$mime.';filename='.$name.';base64,'.base64_encode((string) file_get_contents($file->absolutePath()));

        return $this->send((string) $chatId, ['message' => (string) $caption, 'attachments' => [$dataUri]], $replyTo);
    }

    public function sendLocation(int|string $chatId, float $lat, float $lng, ?string $title = null, ?string $address = null, ?int $replyTo = null): array
    {
        $text = implode("\n", array_filter(['📍 '.($title ?: 'Location'), $address, "https://maps.google.com/?q={$lat},{$lng}"]));

        return $this->sendMessage($chatId, $text, $replyTo);
    }

    /**
     * Resolves a phone number or username to the registered account behind it. An ACI is what messages are
     * sent to and the only sender read back: a number can change hands, the ACI can't.
     */
    public function getChat(int|string $chatId): array
    {
        $recipient = SignalIds::parseRecipient((string) $chatId);
        if (! $recipient) {
            throw new ProviderException('signal', 'Invalid Signal number or username', 'chat_not_found');
        }
        $params = $recipient['type'] === 'number' ? ['recipient' => [$recipient['value']]] : ['username' => [$recipient['value']]];
        $status = $this->rpc('getUserStatus', $params, 20)[0] ?? [];
        $aci = $status['uuid'] ?? null;
        if (! SignalIds::validAci($aci) || ! ($status['isRegistered'] ?? true)) {
            throw new ProviderException('signal', 'Not a Signal user', 'chat_not_found');
        }
        $aci = strtolower($aci);

        return ['id' => SignalIds::aciToInt($aci), 'aci' => $aci, 'type' => 'private', 'is_bot' => true,
            'username' => $recipient['value'], 'first_name' => $recipient['value']];
    }

    public function getMeWithToken(string $token): array
    {
        throw new ProviderException('signal', 'Token verification is not used with Signal', 'unsupported');
    }

    /** $fileId is "{sender ACI}|{attachment id}", as written by SignalInbound. */
    public function downloadFile(string $fileId): DownloadedFile
    {
        [$sender, $id, $mime, $name] = array_pad(explode('|', $fileId, 4), 4, null);
        if (! SignalIds::validAci($sender) || ! $id) {
            throw new ProviderException('signal', 'Unknown Signal attachment', 'media_unavailable');
        }
        $result = $this->rpc('getAttachment', ['id' => $id, 'recipient' => $sender], 60);
        $body = base64_decode((string) (is_array($result) ? ($result['data'] ?? '') : $result), true);
        if ($body === false || $body === '') {
            throw new ProviderException('signal', 'Signal attachment is no longer available', 'media_unavailable');
        }
        $disk = config('bridge.media_disk');
        $path = 'bridge-tmp/'.Str::uuid()->toString();
        Storage::disk($disk)->put($path, $body);

        return new DownloadedFile($disk, $path, $mime ?: null, strlen($body), $name ? rawurldecode($name) : null);
    }

    public function setWebhook(string $url, string $secret): array
    {
        return ['ok' => true, 'note' => 'Not used: replies arrive through bridge:signal-listen'];
    }

    public function getWebhookInfo(): array
    {
        return ['account' => $this->account->identifier(), 'status' => $this->account->status];
    }

    /** "typing…" on Signal while the user's WhatsApp message is on its way (best effort). */
    public function sendTyping(string $aci, bool $stop = false): void
    {
        rescue(fn () => $this->rpc('sendTyping', ['recipient' => [$aci], 'stop' => $stop], 10), report: false);
    }

    /* ---------------------------------------------------------------- linking (no account yet) */

    /** @return string sgnl://linkdevice?… URI to show as a QR code (short-lived) */
    public function startLink(): string
    {
        $uri = (string) ($this->rpc('startLink', [], 20, withAccount: false)['deviceLinkUri'] ?? '');
        if (! str_starts_with($uri, 'sgnl://')) {
            throw new ProviderException('signal', 'signal-cli returned no link', 'provider_unavailable', true);
        }

        return $uri;
    }

    /**
     * Blocks until the QR code was scanned in the Signal app (or the link expired).
     *
     * @return array{number: ?string, aci: string}
     */
    public function finishLink(string $uri): array
    {
        $timeout = (int) ($this->config['link_wait_seconds'] ?? 80);
        $res = $this->rpc('finishLink', ['deviceLinkUri' => $uri, 'deviceName' => (string) $this->config['device_name']], $timeout, withAccount: false);
        if (! SignalIds::validAci($res['aci'] ?? null)) {
            throw new ProviderException('signal', 'Linking did not complete', 'link_failed');
        }

        return ['number' => $res['number'] ?? null, 'aci' => strtolower($res['aci'])];
    }

    /** Removes the account's keys and messages from the daemon's volume. The phone may still list the device. */
    public function deleteLocalData(): void
    {
        $this->rpc('deleteLocalAccountData', ['ignoreRegistered' => true], 30);
    }

    /** @return list<array{number: ?string, aci: ?string}> every account the daemon holds */
    public function listAccounts(): array
    {
        return collect((array) $this->rpc('listAccounts', [], 20, withAccount: false))
            ->map(fn ($a) => is_array($a) ? ['number' => $a['number'] ?? null, 'aci' => isset($a['aci']) || isset($a['uuid']) ? strtolower((string) ($a['aci'] ?? $a['uuid'])) : null]
                : ['number' => is_string($a) ? $a : null, 'aci' => null])
            ->filter(fn ($a) => $a['number'] || $a['aci'])->values()->all();
    }

    /** Deletes an account the daemon holds but the bridge does not know (see bridge:signal-sweep). */
    public function deleteAccountData(string $identifier): void
    {
        $this->rpc('deleteLocalAccountData', ['account' => $identifier, 'ignoreRegistered' => true], 30, withAccount: false);
    }

    /* ---------------------------------------------------------------- internals */

    private function send(string $aci, array $params, ?int $replyTo): array
    {
        if (! SignalIds::validAci($aci)) {
            throw new ProviderException('signal', 'Invalid Signal destination', 'chat_not_found');
        }
        $params['recipient'] = [$aci];
        if (($params['message'] ?? '') === '' && empty($params['attachments'])) {
            $params['message'] = ' ';
        }
        if ($replyTo) {
            $params['quoteTimestamp'] = $replyTo;
            $params['quoteAuthor'] = Cache::get($this->authorKey($replyTo)) ?? $aci;
        }
        $res = $this->rpc('send', $params, 60);

        $result = $res['results'][0] ?? null;
        if ($result && ($result['type'] ?? 'SUCCESS') !== 'SUCCESS') {
            throw $this->sendFailure((string) $result['type'], isset($result['retryAfterSeconds']) ? (int) $result['retryAfterSeconds'] : null);
        }
        $timestamp = (int) ($res['timestamp'] ?? 0);
        if ($timestamp <= 0) {
            throw new ProviderException('signal', 'signal-cli returned no timestamp', 'signal_error');
        }
        $this->rememberAuthor($timestamp, (string) $this->account->aci);

        return [
            'message_id' => $timestamp,
            'date' => intdiv($timestamp, 1000),
            'chat' => ['id' => SignalIds::aciToInt($aci), 'type' => 'private'],
        ];
    }

    /** Who wrote a message: a quote needs the timestamp AND the author. */
    public function rememberAuthor(int $timestamp, string $aci): void
    {
        Cache::put($this->authorKey($timestamp), strtolower($aci), now()->addDays(self::KEEP_IDS_DAYS));
    }

    private function authorKey(int $timestamp): string
    {
        return "signal:author:{$this->account->id}:{$timestamp}";
    }

    private function rpc(string $method, array $params, int $timeout, bool $withAccount = true): mixed
    {
        if ($withAccount) {
            if (! $this->account->aci) {
                throw new ProviderException('signal', 'Signal account is not linked', 'forbidden');
            }
            $params['account'] = $this->account->identifier();
        }
        $body = ['jsonrpc' => '2.0', 'method' => $method, 'id' => (string) Str::uuid()];
        if ($params) {
            $body['params'] = $params;
        }
        try {
            $res = Http::baseUrl(rtrim((string) $this->config['url'], '/'))->acceptJson()->asJson()
                ->connectTimeout(5)->timeout($timeout + 5)->post('/api/v1/rpc', $body);
        } catch (ConnectionException) {
            throw ProviderException::connection('signal', 'Connection to signal-cli failed');
        }
        if ($res->serverError() && ! $res->json('error')) {
            throw new ProviderException('signal', 'signal-cli error '.$res->status(), 'provider_unavailable', true, 30, $res->status());
        }
        if ($error = $res->json('error')) {
            throw $this->rpcFailure((string) ($error['message'] ?? 'signal-cli error'), (int) ($error['code'] ?? 0), $res->status());
        }
        if ($res->failed()) {
            throw new ProviderException('signal', 'signal-cli HTTP '.$res->status(), 'signal_error', false, null, $res->status());
        }

        return $res->json('result');
    }

    private function rpcFailure(string $message, int $code, int $status): ProviderException
    {
        $mapped = match (true) {
            (bool) preg_match('/authoriz|not registered|account does not exist|unknown account|deauthoriz|device.*(removed|unlinked)/i', $message) => 'forbidden',
            (bool) preg_match('/rate.?limit|429/i', $message) => 'rate_limited',
            (bool) preg_match('/unregistered|not a signal user|invalid recipient|unknown recipient/i', $message) => 'chat_not_found',
            (bool) preg_match('/timeout|timed out|network|connection/i', $message) => 'provider_unavailable',
            (bool) preg_match('/attachment.*(not found|missing)/i', $message) => 'media_unavailable',
            default => 'signal_error',
        };
        $retryable = in_array($mapped, ['provider_unavailable', 'rate_limited'], true);

        return new ProviderException('signal', mb_substr($message, 0, 300), $mapped, $retryable, $retryable ? 30 : null, $status);
    }

    private function sendFailure(string $type, ?int $retryAfter): ProviderException
    {
        return match ($type) {
            'RATE_LIMIT_FAILURE' => new ProviderException('signal', 'Signal rate limit', 'rate_limited', true, $retryAfter ?? 60),
            'NETWORK_FAILURE' => new ProviderException('signal', 'Signal network failure', 'provider_unavailable', true, 30),
            'UNREGISTERED_FAILURE' => new ProviderException('signal', 'The destination left Signal', 'chat_not_found'),
            default => new ProviderException('signal', 'Signal send failed: '.$type, 'signal_error'),
        };
    }
}
