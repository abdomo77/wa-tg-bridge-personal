<?php

namespace App\Http\Controllers\Api;

use App\Bridge\Services\TelegramAccountManager;
use App\Bridge\Support\Destinations;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The user's own Telegram account (Telegram account mode). Login codes and passwords are passed to
 * baileys-service and never stored or logged; the resulting session is stored encrypted and never returned.
 */
class TelegramAccountController extends Controller
{
    public function __construct(private readonly TelegramAccountManager $accounts) {}

    public function show(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        return response()->json(['account' => $this->accounts->status($request->user())]);
    }

    public function login(Request $request, string $step): JsonResponse
    {
        $this->ensureEnabled();
        abort_unless(in_array($step, ['qr', 'start', 'code', 'password'], true), 404);
        $data = $request->validate(match ($step) {
            'qr' => ['consent' => ['accepted']],
            'start' => ['consent' => ['accepted'], 'phone' => ['required', 'string', 'regex:/^\+?[1-9]\d{7,14}$/']],
            'code' => ['code' => ['required', 'string', 'max:10']],
            'password' => ['password' => ['required', 'string', 'max:256']],
        });
        unset($data['consent']);

        return response()->json(['account' => $this->accounts->login($request->user(), $step, $data)]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->ensureEnabled();
        $account = $request->user()->telegramAccount()->first();
        if ($account) {
            $this->accounts->unlink($account, $request->user());
        }

        return response()->json(['ok' => true]);
    }

    private function ensureEnabled(): void
    {
        abort_unless(Destinations::enabled(Destinations::TELEGRAM) && Destinations::telegramMode() === 'account', 404);
    }
}
