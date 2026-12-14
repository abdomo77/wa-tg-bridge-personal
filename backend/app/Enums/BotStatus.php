<?php

namespace App\Enums;

enum BotStatus: string
{
    case Pending = 'pending';
    case Verified = 'verified';
    case Failed = 'failed';
    case Revoked = 'revoked';
}
