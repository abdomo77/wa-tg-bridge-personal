<?php

namespace App\Http\Middleware;

use App\Bridge\Support\Destinations;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates X-Bridge-Signature (HMAC-SHA256 of the raw body with BAILEYS_SECRET) sent by baileys-service.
 * Scope 'whatsapp' requires WHATSAPP_DRIVER=baileys, scope 'telegram' requires Telegram account mode.
 */
class VerifyBaileysSignature
{
    public function handle(Request $request, Closure $next, string $scope = 'whatsapp'): Response
    {
        $enabled = $scope === 'telegram'
            ? Destinations::enabled('telegram') && Destinations::telegramMode() === 'account'
            : config('bridge.whatsapp.driver') === 'baileys';
        $secret = (string) config($scope === 'telegram' ? 'bridge.telegram.sidecar_secret' : 'bridge.whatsapp.baileys_secret');
        $header = (string) $request->header('X-Bridge-Signature');
        if (! $enabled || strlen($secret) < 16 || ! str_starts_with($header, 'sha256=')) {
            return response('Invalid signature', 401);
        }
        if (! hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $header)) {
            return response('Invalid signature', 401);
        }

        return $next($request);
    }
}
