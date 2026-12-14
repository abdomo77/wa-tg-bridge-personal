<?php

namespace App\Models;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MessageEvent extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['content'];

    protected function casts(): array
    {
        return [
            'direction' => MessageDirection::class,
            'status' => MessageStatus::class,
            'type' => MessageType::class,
            'content' => 'encrypted:array',
            'is_test' => 'boolean',
            'received_at' => 'datetime',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(BridgeConnection::class, 'bridge_connection_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(DeliveryAttempt::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(MediaAttachment::class);
    }

    /** Status transitions are monotonic: a late "delivered" webhook must not undo "read". */
    public function advanceTo(MessageStatus $status, array $extra = []): void
    {
        if ($status->rank() < $this->status->rank() && $status !== MessageStatus::Failed) {
            return;
        }
        $this->fill($extra + ['status' => $status])->save();
    }
}
