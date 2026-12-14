<?php

namespace App\Bridge\Services;

use App\Bridge\Contracts\WhatsAppGateway;
use App\Bridge\Support\ProviderException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * System notices sent by the platform itself (not forwarded content). Throttled per recipient and topic,
 * and only sent inside the customer-service window (the recipient wrote to us recently).
 */
class WhatsAppNotifier
{
    public function __construct(private readonly WhatsAppGateway $whatsapp) {}

    public function notify(string $waId, string $topic, string $text, int $throttleSeconds = 3600, ?string $context = null): void
    {
        if ($throttleSeconds > 0 && ! Cache::add("wa-notice:{$waId}:{$topic}", 1, $throttleSeconds)) {
            return;
        }
        try {
            $this->whatsapp->sendText($waId, $text, $context);
        } catch (ProviderException $e) {
            Log::warning('bridge.notice_failed', ['topic' => $topic, 'code' => $e->errorCode]);
        }
    }
}
