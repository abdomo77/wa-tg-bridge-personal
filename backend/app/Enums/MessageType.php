<?php

namespace App\Enums;

enum MessageType: string
{
    case Text = 'text';
    case Image = 'image';
    case Video = 'video';
    case Voice = 'voice';
    case Audio = 'audio';
    case Document = 'document';
    case Sticker = 'sticker';
    case Location = 'location';
    case Unsupported = 'unsupported';

    public function isMedia(): bool
    {
        return in_array($this, [self::Image, self::Video, self::Voice, self::Audio, self::Document, self::Sticker], true);
    }
}
