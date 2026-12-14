<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ApplyWhatsAppStatus;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\WebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class WhatsAppWebhookController extends Controller
{
    /** Meta subscription handshake. */
    public function verify(Request $request): Response
    {
        $token = (string) config('bridge.whatsapp.verify_token');
        if ($request->query('hub_mode') === 'subscribe' && $token !== '' && hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /**
     * Signature is verified by middleware. We only dedupe + enqueue here and ACK immediately,
     * so Meta never waits for message delivery.
     */
    public function receive(Request $request): Response
    {
        $payload = $request->json()->all();
        if (($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return response('ignored', 200);
        }
        // Webhooks from baileys-service carry the fixed id 'baileys' (and are only accepted on /webhooks/baileys).
        $ourNumber = $request->is('webhooks/baileys') ? 'baileys' : (string) config('bridge.whatsapp.phone_number_id');

        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                if (($change['field'] ?? '') !== 'messages') {
                    continue;
                }
                // Only accept events addressed to OUR phone number id.
                if ($ourNumber !== '' && ($value['metadata']['phone_number_id'] ?? null) !== $ourNumber) {
                    Log::warning('bridge.wa_foreign_number');
                    continue;
                }
                foreach ($value['messages'] ?? [] as $message) {
                    // Replay protection: reject events older than 72h (dedupe already blocks exact replays).
                    if (isset($message['timestamp']) && (int) $message['timestamp'] < now()->subDays(3)->timestamp) {
                        continue;
                    }
                    if (isset($message['id']) && WebhookEvent::claim('whatsapp', $message['id'], 'message')) {
                        ProcessWhatsAppWebhook::dispatch($message);
                    }
                }
                foreach ($value['statuses'] ?? [] as $status) {
                    if (isset($status['id'], $status['status']) && WebhookEvent::claim('whatsapp', "status:{$status['id']}:{$status['status']}", 'status')) {
                        ApplyWhatsAppStatus::dispatch($status);
                    }
                }
            }
        }

        return response('EVENT_RECEIVED', 200);
    }
}
