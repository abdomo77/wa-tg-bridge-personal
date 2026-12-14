<?php

namespace App\Enums;

enum MessageDirection: string
{
    case WhatsAppToTelegram = 'wa_to_tg';
    case TelegramToWhatsApp = 'tg_to_wa';
}
