<?php

namespace App\Http\Controllers\Webhooks;

use App\Bridge\Services\TelegramAccountManager;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessTelegramUpdate;
use App\Models\TelegramAccount;
use App\Models\WebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TelegramWebhookController extends Controller
{
    /** Central bridge bot (Bot API webhook, secret-token verified). */
    public function receive(Request $request): Response
    {
        $secret = (string) config('bridge.telegram.webhook_secret');
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            return response('Forbidden', 403);
        }

        return $this->accept($request->json()->all(), 'tgbot');
    }

    /**
     * Pushed by baileys-service (HMAC verified by middleware) for users' own Telegram accounts:
     * bot replies {account_id, update_id, message|message_reaction}, and the events "boot" (the service restarted
     * and needs the sessions again) and "revoked" (the user ended the session from Telegram → Devices).
     */
    public function receiveFromAccount(Request $request, TelegramAccountManager $accounts): Response
    {
        $payload = $request->json()->all();
        if (($payload['event'] ?? null) === 'boot') {
            $accounts->reconnectAllLater();

            return response('ok', 200);
        }
        $account = TelegramAccount::query()->find((int) ($payload['account_id'] ?? 0));
        if (! $account) {
            return response('ok', 200);
        }
        if (($payload['event'] ?? null) === 'revoked') {
            $accounts->markRevoked($account, (string) ($payload['reason'] ?? 'session_revoked'));

            return response('ok', 200);
        }
        if (! $account->isActive()) {
            return response('ok', 200);
        }
        unset($payload['account_id'], $payload['event']);

        return $this->accept($payload, 'tg:'.$account->id);
    }

    private function accept(array $update, string $space): Response
    {
        if (! isset($update['update_id'])) {
            return response('ok', 200);
        }
        // Replay protection: ignore updates whose message is older than 72h.
        $date = $update['message']['date'] ?? $update['message_reaction']['date'] ?? null;
        if ($date !== null && (int) $date < now()->subDays(3)->timestamp) {
            return response('ok', 200);
        }
        $externalId = $space === 'tgbot' ? (string) $update['update_id'] : $space.':'.$update['update_id'];
        if (WebhookEvent::claim('telegram', $externalId, isset($update['message']) ? 'message' : (isset($update['message_reaction']) ? 'reaction' : 'other'))) {
            ProcessTelegramUpdate::dispatch($update, $space);
        }

        return response('ok', 200);
    }
}
