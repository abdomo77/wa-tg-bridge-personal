<?php

namespace App\Console\Commands;

use App\Bridge\Signal\SignalEventStream;
use App\Bridge\Support\Destinations;
use GuzzleHttp\Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Long-running listener for the Signal destination, started next to signal-cli by runtime/start.sh.
 * Holds one connection to signal-cli's event stream for all linked accounts and reconnects with back-off.
 */
class ListenSignalEvents extends Command
{
    protected $signature = 'bridge:signal-listen {--once : Stop when the stream ends (for debugging)}';

    protected $description = 'Receive replies of Signal destinations from the signal-cli daemon';

    private bool $stopping = false;

    public function handle(SignalEventStream $stream): int
    {
        if (! Destinations::enabled(Destinations::SIGNAL)) {
            $this->warn('The Signal destination is disabled (BRIDGE_SIGNAL_ENABLED=false). Waiting...');
        }
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stopping = true);
            pcntl_signal(SIGINT, fn () => $this->stopping = true);
        }
        $client = new Client(['base_uri' => rtrim((string) config('bridge.signal.url'), '/'), 'http_errors' => true]);
        $delay = 1;

        while (! $this->stopping) {
            if (! Destinations::enabled(Destinations::SIGNAL)) {
                sleep(30);

                continue;
            }
            unset($accounts);
            try {
                $headers = ['Accept' => 'text/event-stream'];
                if ($last = Cache::get(SignalEventStream::LAST_ID_KEY)) {
                    $headers['Last-Event-ID'] = $last;
                }
                // signal-cli sends a keep-alive every 15 s: no byte for 60 s means the connection is dead.
                $res = $client->get('/api/v1/events', ['stream' => true, 'headers' => $headers, 'connect_timeout' => 5, 'read_timeout' => 60]);
                $this->info('Connected to signal-cli');
                $delay = 1;
                // signal-cli streams only the accounts linked before this connection: reconnect when one is added.
                $accounts = Cache::get(SignalEventStream::ACCOUNTS_VERSION_KEY);
                $handled = $stream->consume($res->getBody(), fn () => $this->stopping || Cache::get(SignalEventStream::ACCOUNTS_VERSION_KEY) !== $accounts);
                $this->line("Stream ended after {$handled} events");
            } catch (Throwable $e) {
                $this->warn('signal-cli stream: '.mb_substr($e->getMessage(), 0, 200));
            }
            if ($this->option('once')) {
                break;
            }
            if ($this->stopping) {
                break;
            }
            if (isset($accounts) && Cache::get(SignalEventStream::ACCOUNTS_VERSION_KEY) !== $accounts) {
                unset($accounts); // an account was linked: reconnect at once

                continue;
            }
            sleep($delay);
            $delay = min($delay * 2, 30);
        }

        return self::SUCCESS;
    }
}
