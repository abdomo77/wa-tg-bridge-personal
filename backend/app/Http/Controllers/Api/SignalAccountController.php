<?php

namespace App\Http\Controllers\Api;

use App\Bridge\Services\SignalAccountManager;
use App\Bridge\Support\Destinations;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The user's own Signal account (Signal destination), linked by scanning a QR code in the Signal app.
 * The dashboard polls show() while the QR code is on screen.
 */
class SignalAccountController extends Controller
{
    public function __construct(private readonly SignalAccountManager $accounts) {}

    public function show(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        return response()->json(['account' => $this->accounts->status($request->user())]);
    }

    public function link(Request $request): JsonResponse
    {
        $this->ensureEnabled();
        $request->validate(['consent' => ['accepted']]);

        return response()->json(['account' => $this->accounts->link($request->user())]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->ensureEnabled();
        $account = $request->user()->signalAccount()->first();
        if ($account) {
            $this->accounts->unlink($account, $request->user());
        }

        return response()->json(['ok' => true]);
    }

    private function ensureEnabled(): void
    {
        abort_unless(Destinations::enabled(Destinations::SIGNAL), 404);
    }
}
