<?php

namespace App\Enums;

enum MessageStatus: string
{
    case Queued = 'queued';
    case Held = 'held';       // waiting for the WhatsApp customer-service window to reopen
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';
    case Failed = 'failed';
    case Dropped = 'dropped'; // intentionally not delivered (stale connection, loop guard...)

    public function rank(): int
    {
        return match ($this) {
            self::Queued, self::Held => 0,
            self::Sent => 1,
            self::Delivered => 2,
            self::Read => 3,
            self::Failed, self::Dropped => 4,
        };
    }

    public function isRetryable(): bool
    {
        return $this === self::Failed;
    }
}
