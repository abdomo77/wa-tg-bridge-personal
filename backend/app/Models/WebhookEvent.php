<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class WebhookEvent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['processed_at' => 'datetime'];
    }

    /**
     * Atomically claims a provider event id. Returns false when it was already seen (duplicate delivery).
     */
    public static function claim(string $provider, string $externalId, string $kind): bool
    {
        return DB::table('webhook_events')->insertOrIgnore([
            'provider' => $provider,
            'external_id' => mb_substr($externalId, 0, 191),
            'kind' => $kind,
            'status' => 'received',
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;
    }

    public static function mark(string $provider, string $externalId, string $status): void
    {
        static::query()->where('provider', $provider)->where('external_id', $externalId)
            ->update(['status' => $status, 'processed_at' => now()]);
    }
}
