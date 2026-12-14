<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class SystemSetting extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }

    public const DEFAULTS = [
        'bridge.paused' => false,             // global kill-switch ("maintenance mode" for routing)
        'bridge.maintenance_message' => null,
        'limits.user_messages_per_minute' => null, // null => config default
        'limits.bot_messages_per_minute' => null,
        'limits.max_replies_per_inbound' => null,
    ];

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = Cache::remember('system_settings', 60, fn () => static::query()->pluck('value', 'key')->all());

        return array_key_exists($key, $all) ? $all[$key] : ($default ?? (self::DEFAULTS[$key] ?? null));
    }

    public static function put(string $key, mixed $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget('system_settings');
    }
}
