<?php

namespace App\Enums;

enum ConnectionStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Paused = 'paused';
    case Disconnected = 'disconnected';

    public function isLive(): bool
    {
        return $this === self::Active || $this === self::Paused;
    }
}
