<?php

namespace App\Bridge\Services;

use App\Enums\MessageDirection;
use App\Models\UsageRecord;
use App\Models\User;

class UsageService
{
    public function recordCost(int $userId, int $micros): void
    {
        if ($micros <= 0) {
            return;
        }
        $date = now()->toDateString();
        \Illuminate\Support\Facades\DB::table('usage_records')->insertOrIgnore([
            'user_id' => $userId, 'date' => $date, 'period' => now()->format('Y-m'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        UsageRecord::query()->where('user_id', $userId)->where('date', $date)->increment('provider_cost_micros', $micros);
    }

    public function record(User|int $user, MessageDirection $direction, ?int $latencyMs = null, bool $failed = false): void
    {
        $userId = $user instanceof User ? $user->id : $user;
        $date = now()->toDateString();
        \Illuminate\Support\Facades\DB::table('usage_records')->insertOrIgnore([
            'user_id' => $userId, 'date' => $date, 'period' => now()->format('Y-m'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $inc = $failed ? ['failed_count' => 1] : [
            $direction === MessageDirection::WhatsAppToTelegram ? 'inbound_count' : 'outbound_count' => 1,
        ];
        if (! $failed) {
            $cost = $direction === MessageDirection::TelegramToWhatsApp
                ? config('bridge.costs.whatsapp_outbound_micros') : config('bridge.costs.telegram_outbound_micros');
            if ($cost > 0) {
                $inc['provider_cost_micros'] = $cost;
            }
        }
        if (! $failed && $latencyMs !== null) {
            $inc['latency_ms_total'] = $latencyMs;
            $inc['latency_samples'] = 1;
        }
        UsageRecord::query()->where('user_id', $userId)->where('date', $date)->incrementEach($inc);
    }
}
