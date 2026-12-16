<?php

namespace App\Http\Controllers\Api;

use App\Bridge\Services\ConnectionManager;
use App\Bridge\Services\SignalAccountManager;
use App\Bridge\Services\TelegramAccountManager;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\AuditLog;
use App\Models\BridgeConnection;
use App\Bridge\Contracts\WhatsAppGateway;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

class SettingsController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'locale' => ['sometimes', 'in:en,ar'],
            'store_message_content' => ['sometimes', 'boolean'],
            'retention_days' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'notification_preferences' => ['sometimes', 'array'],
            'notification_preferences.email_on_failure' => ['boolean'],
            'notification_preferences.email_on_disconnect' => ['boolean'],
        ]);
        $user = $request->user();
        $user->fill($data)->save();
        if (array_key_exists('store_message_content', $data) && ! $data['store_message_content']) {
            $user->messageEvents()->whereNotNull('content')->update(['content' => null]); // opt-out wipes stored content
        }
        AuditLog::record('settings.updated', $user, $user, ['fields' => array_keys($data)]);

        return response()->json(['user' => new UserResource($user)]);
    }

    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()],
        ]);
        $request->user()->update(['password' => $data['password']]);
        AuditLog::record('auth.password_changed', $request->user(), $request->user());

        return response()->json(['ok' => true]);
    }

    public function revokeConsent(Request $request, ConnectionManager $connections): JsonResponse
    {
        $user = $request->user();
        BridgeConnection::query()->where('user_id', $user->id)->whereIn('status', ['active', 'paused'])
            ->get()->each(fn ($c) => $connections->disconnect($c, $user, 'consent_revoked'));
        $user->forceFill(['transfer_consent_at' => null])->save();
        AuditLog::record('privacy.consent_revoked', $user, $user);

        return response()->json(['ok' => true]);
    }

    /** GDPR-style export of everything we store about the user. */
    public function export(Request $request): JsonResponse
    {
        $user = $request->user();
        AuditLog::record('privacy.export', $user, $user);

        return response()->json([
            'exported_at' => now()->toIso8601String(),
            'account' => new UserResource($user),
            'whatsapp_identities' => $user->whatsappIdentities()->get(['phone_e164', 'verified_at', 'created_at']),
            'telegram_bots' => $user->telegramBots()->get(['platform', 'username', 'telegram_id', 'status', 'verified_at', 'created_at']),
            'telegram_account' => $user->telegramAccount?->only(['username', 'display_name', 'status', 'consented_at', 'created_at']),
            'signal_account' => $user->signalAccount?->only(['number', 'status', 'consented_at', 'created_at']),
            'connections' => $user->connections()->get(['id', 'status', 'version', 'activated_at', 'disconnected_at']),
            'messages' => $user->messageEvents()->latest('id')->limit(5000)->get()
                ->map(fn ($e) => [
                    'direction' => $e->direction->value, 'type' => $e->type->value, 'status' => $e->status->value,
                    'content' => $user->store_message_content ? $e->content : null, 'created_at' => $e->created_at?->toIso8601String(),
                ]),
        ])->header('Content-Disposition', 'attachment; filename="bridge-export.json"');
    }

    public function destroy(Request $request, ConnectionManager $connections): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $user = $request->user();
        // End the user's Telegram session (it disappears from their Devices) before the encrypted copy is deleted.
        if ($user->telegramAccount) {
            app(TelegramAccountManager::class)->unlink($user->telegramAccount, $user, 'account_deleted');
        }
        // Same for Signal: its keys are deleted from /state/signal.
        if ($user->signalAccount) {
            app(SignalAccountManager::class)->unlink($user->signalAccount, $user, 'account_deleted');
        }
        // Log out first: logout() cycles the remember token and would re-save a deleted user.
        Auth::guard('web')->logout();
        DB::transaction(function () use ($user, $connections) {
            BridgeConnection::query()->where('user_id', $user->id)->whereIn('status', ['active', 'paused'])
                ->get()->each(fn ($c) => $connections->disconnect($c, $user, 'account_deleted'));
            AuditLog::record('account.deleted', null, null, ['user_id' => $user->id], null);
            $user->tokens()->delete();
            $user->delete(); // cascades identities, bots, connections, events, mappings, media rows, usage
        });
        if ($request->hasSession()) {
            $request->session()->invalidate();
        }

        return response()->json(['ok' => true]);
    }

    public function whatsappSession(): JsonResponse
    {
        if (config('bridge.whatsapp.driver') !== 'baileys') {
            return response()->json(['driver' => 'cloud']);
        }
        try {
            $status = app(WhatsAppGateway::class)->status();
        } catch (\Throwable) {
            return response()->json(['driver' => 'baileys', 'connection' => 'service_down', 'qr' => null, 'me' => null]);
        }
        if ($number = $status['me']['number'] ?? null) {
            Cache::put('baileys:number', (string) $number, 60);
        }

        return response()->json(['driver' => 'baileys'] + array_intersect_key($status, array_flip(['connection', 'qr', 'me'])));
    }

    public function whatsappLogout(Request $request): JsonResponse
    {
        abort_unless(config('bridge.whatsapp.driver') === 'baileys', 404);
        app(WhatsAppGateway::class)->logout();
        Cache::forget('baileys:number');
        AuditLog::record('whatsapp.logout', $request->user());

        return response()->json(['ok' => true]);
    }
}
