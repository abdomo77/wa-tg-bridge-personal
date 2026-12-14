<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Validates X-Hub-Signature-256 (HMAC-SHA256 of the raw body with the Meta app secret). */
class VerifyMetaSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('bridge.whatsapp.app_secret');
        $header = (string) $request->header('X-Hub-Signature-256');
        if ($secret === '' || ! str_starts_with($header, 'sha256=')) {
            return response('Invalid signature', 401);
        }
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        if (! hash_equals($expected, $header)) {
            return response('Invalid signature', 401);
        }

        return $next($request);
    }
}
