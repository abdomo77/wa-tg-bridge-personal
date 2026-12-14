<?php

namespace App\Bridge\Support;

use App\Bridge\Contracts\WhatsAppGateway;
use App\Bridge\Providers\BaileysWhatsAppGateway;
use Illuminate\Support\Facades\Cache;

/** The central WhatsApp number users message (digits only). */
final class BusinessNumber
{
    public static function get(): string
    {
        $configured = preg_replace('/\D/', '', (string) config('bridge.whatsapp.business_number'));
        if (config('bridge.whatsapp.driver') !== 'baileys') {
            return $configured;
        }

        // With WhatsApp Web the number is whatever phone scanned the QR: ask the session.
        // Only a linked session is cached; until then fall back to the configured number (if any).
        if ($cached = Cache::get('baileys:number')) {
            return $cached;
        }
        try {
            $gw = app(WhatsAppGateway::class);
            $number = $gw instanceof BaileysWhatsAppGateway ? preg_replace('/\D/', '', (string) ($gw->status()['me']['number'] ?? '')) : '';
        } catch (\Throwable) {
            $number = '';
        }
        if ($number !== '') {
            Cache::put('baileys:number', $number, 60);

            return $number;
        }

        return $configured;
    }
}
