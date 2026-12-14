<?php

namespace App\Http\Controllers\Webhooks;

use App\Bridge\Support\Destinations;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessSlackEvent;
use App\Models\WebhookEvent;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Slack Events API (when "slack" is one of BRIDGE_DESTINATIONS). Requests are signed with the app's signing secret:
 * X-Slack-Signature = "v0=" + HMAC-SHA256("v0:{timestamp}:{raw body}"). Slack expects an answer within 3s,
 * so events are only verified, de-duplicated by event_id and queued here.
 */
class SlackWebhookController extends Controller
{
    public function receive(Request $request): Response
    {
        $cfg = Destinations::slackConfig();
        $secret = (string) $cfg['signing_secret'];
        $timestamp = (string) $request->header('X-Slack-Request-Timestamp');
        $signature = (string) $request->header('X-Slack-Signature');
        if (! Destinations::enabled('slack') || strlen($secret) < 16 || ! ctype_digit($timestamp)
            || abs(time() - (int) $timestamp) > 300 // replay protection
            || ! hash_equals('v0='.hash_hmac('sha256', "v0:{$timestamp}:".$request->getContent(), $secret), $signature)) {
            return response('Invalid signature', 401);
        }

        // The raw body, not $request->json(): the global TrimStrings middleware would strip meaningful spaces
        // inside rich-text elements (" and plain" -> "and plain").
        $payload = json_decode($request->getContent(), true) ?: [];
        if (($payload['type'] ?? '') === 'url_verification') {
            return response()->json(['challenge' => (string) ($payload['challenge'] ?? '')]);
        }
        if (isset($cfg['team_id']) && ($payload['team_id'] ?? null) !== $cfg['team_id']) {
            return response('Wrong workspace', 403);
        }
        $event = $payload['event'] ?? null;
        $eventId = (string) ($payload['event_id'] ?? '');
        if (($payload['type'] ?? '') !== 'event_callback' || ! is_array($event) || $eventId === '' || ($event['type'] ?? '') !== 'message') {
            return response('ok', 200);
        }
        if (WebhookEvent::claim('slack', $eventId, (string) ($event['subtype'] ?? 'message'))) {
            ProcessSlackEvent::dispatch($event, $eventId, $cfg['team_id'] ?? null, $cfg['user_id'] ?? null);
        }

        return response('ok', 200);
    }
}
