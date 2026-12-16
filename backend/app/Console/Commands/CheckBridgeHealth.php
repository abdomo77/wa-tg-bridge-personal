<?php

namespace App\Console\Commands;

use App\Bridge\Support\Destinations;
use App\Bridge\Support\ProviderException;
use App\Models\BridgeConnection;
use App\Models\MessageEvent;
use Illuminate\Console\Command;

class CheckBridgeHealth extends Command
{
    protected $signature = 'bridge:health-check';

    protected $description = 'Check that connected Telegram bots still exist and compute per-bot health from recent delivery results';

    public function handle(): int
    {
        BridgeConnection::query()->where('status', 'active')->with('telegramBot.telegramAccount')->chunkById(200, function ($conns) {
            foreach ($conns as $conn) {
                $bot = $conn->telegramBot;
                $status = 'healthy';
                $error = null;
                try {
                    $chat = Destinations::gateway($bot)->getChat(match (true) {
                        (bool) $bot->telegram_account_id => '@'.$bot->username,
                        $bot->platform === Destinations::SIGNAL => (string) $bot->username, // routing stays on the verified ACI
                        default => $bot->telegram_id,
                    });
                    if (isset($chat['username']) && strcasecmp($chat['username'], $bot->username) !== 0) {
                        $bot->username = $chat['username']; // username changed; routing uses the immutable id anyway
                    }
                } catch (ProviderException $e) {
                    // getChat on another bot is not documented for bot-to-bot; a failure here is inconclusive.
                    $status = 'unknown';
                }
                if ($status !== 'down') {
                    $recent = MessageEvent::query()->where('bridge_connection_id', $conn->id)->where('created_at', '>', now()->subHour());
                    $total = (clone $recent)->count();
                    $failed = (clone $recent)->where('status', 'failed')->count();
                    if ($total >= 5 && $failed / $total > 0.3) {
                        $status = 'degraded';
                    } elseif ($bot->last_seen_at?->gt(now()->subDay())) {
                        $status = 'healthy'; // replies were received recently
                    }
                }
                $bot->forceFill(['health_status' => $status, 'last_health_check_at' => now(), 'last_error' => $error ?? $bot->last_error])->save();
                usleep(50_000); // stay well below Telegram limits
            }
        });

        return self::SUCCESS;
    }
}
