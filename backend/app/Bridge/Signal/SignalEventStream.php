<?php

namespace App\Bridge\Signal;

use App\Jobs\ProcessSignalEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Http\Message\StreamInterface;

/**
 * Reads signal-cli's Server-Sent Events (GET /api/v1/events: every linked account, one stream) and queues the
 * messages of known destinations. Each event looks like:
 *   id:<run>-<seq>\nevent:receive\ndata:{"account":"+20…","envelope":{…}}\n\n
 * The last event id is kept in the cache: after a reconnect signal-cli replays what was missed (up to 1000).
 */
class SignalEventStream
{
    public const LAST_ID_KEY = 'signal:last-event-id';

    /**
     * Bumped whenever an account is linked. signal-cli streams only the accounts that existed when the client
     * connected, so the listener reconnects (resuming from the last event id) to include the new one.
     */
    public const ACCOUNTS_VERSION_KEY = 'signal:accounts-version';

    public static function accountsChanged(): void
    {
        Cache::forever(self::ACCOUNTS_VERSION_KEY, (string) Str::uuid());
    }

    public function __construct(private readonly SignalInbound $inbound) {}

    /** Consumes the stream until it ends or $stop() returns true. @return int events handled */
    public function consume(StreamInterface $body, callable $stop): int
    {
        $buffer = '';
        $count = 0;
        while (! $body->eof() && ! $stop()) {
            $chunk = $body->read(8192);
            if ($chunk === '') {
                if ($body->getMetadata('timed_out')) {
                    break; // no keep-alive for read_timeout seconds: the connection is dead, reconnect
                }

                continue;
            }
            $buffer .= str_replace("\r\n", "\n", $chunk);
            while (($pos = strpos($buffer, "\n\n")) !== false) {
                $block = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 2);
                if ($this->handleBlock($block)) {
                    $count++;
                }
            }
            if (strlen($buffer) > 8 * 1024 * 1024) {
                $buffer = ''; // a broken event never fills the memory
            }
        }

        return $count;
    }

    /** One SSE event block. Returns true when it was a data event. */
    public function handleBlock(string $block): bool
    {
        $id = null;
        $data = [];
        foreach (explode("\n", $block) as $line) {
            if ($line === '' || $line[0] === ':') {
                continue; // keep-alive comment
            }
            [$field, $value] = array_pad(explode(':', $line, 2), 2, '');
            $value = str_starts_with($value, ' ') ? substr($value, 1) : $value;
            match ($field) {
                'id' => $id = $value,
                'data' => $data[] = $value,
                default => null,
            };
        }
        if (! $data) {
            return false;
        }
        $this->handleData(implode("\n", $data));
        if ($id !== null && $id !== '') {
            Cache::forever(self::LAST_ID_KEY, $id);
        }

        return true;
    }

    /** @return string what happened to it (accept()'s key or drop reason, or "invalid") */
    public function handleData(string $json): string
    {
        $event = json_decode($json, true);
        $account = $event['account'] ?? null;
        $envelope = $event['envelope'] ?? null;
        if (! is_string($account) || ! is_array($envelope)) {
            return 'invalid';
        }
        // Filtered here, before the queue: other people's messages are never stored anywhere.
        $result = $this->inbound->accept($account, $envelope);
        if (str_contains($result, ':')) {
            ProcessSignalEvent::dispatch($account, $envelope);
        } elseif (! in_array($result, ['not_a_message', 'unknown_sender', 'group', 'duplicate'], true)) {
            Log::info('bridge.signal_event_dropped', ['reason' => $result]);
        }

        return $result;
    }
}
