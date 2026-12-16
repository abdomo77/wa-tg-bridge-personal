<?php

namespace App\Http\Controllers\Api;

use App\Bridge\Services\BotVerification;
use App\Bridge\Services\ConnectionManager;
use App\Bridge\Services\PhoneVerification;
use App\Bridge\Services\SignalAccountManager;
use App\Bridge\Services\TelegramAccountManager;
use App\Bridge\Support\BusinessNumber;
use App\Bridge\Support\Destinations;
use App\Bridge\Support\ProviderException;
use App\Enums\BotStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BridgeConnection;
use App\Models\TelegramAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Onboarding + connection management for the authenticated user.
 * Every lookup is scoped through $request->user() (tenant isolation).
 */
class BridgeController extends Controller
{
    public function __construct(
        private readonly ConnectionManager $connections,
        private readonly PhoneVerification $phones,
        private readonly BotVerification $bots,
    ) {}

    public function state(Request $request): JsonResponse
    {
        $user = $request->user();
        $identity = $user->whatsappIdentities()->latest('id')->first();
        $bots = $user->telegramBots()->whereIn('status', ['pending', 'verified', 'failed'])->latest('id')->get();
        $conn = BridgeConnection::query()->where('user_id', $user->id)->whereIn('status', ['active', 'paused'])
            ->with('telegramBot')->latest('id')->first();
        $businessNumber = BusinessNumber::get();

        $step = match (true) {
            ! $identity?->verified_at => 'whatsapp',
            ! $bots->contains(fn ($b) => $b->isVerified()) => 'telegram',
            ! $conn => 'activate',
            default => 'done',
        };

        return response()->json([
            'step' => $step,
            'business_number' => $businessNumber,
            'click_to_chat' => $businessNumber ? "https://wa.me/{$businessNumber}" : null,
            'bridge_bot_username' => config('bridge.telegram.bot_username'),
            // Where users may send their messages, how Telegram is reached, and one-tap bot suggestions.
            'destinations' => Destinations::available(),
            'slack_account' => $user->slack_account
                ? array_intersect_key($user->slack_account, array_flip(['workspace', 'member']))
                    + ['client_session' => ! empty($user->slack_account['client_token'])]
                : (config('bridge.slack.user_token') && config('bridge.slack.signing_secret') ? ['manual' => true] : null),
            'slack_webhook' => rtrim(config('app.url'), '/').'/webhooks/slack',
            'telegram_mode' => Destinations::telegramMode(),
            'quick_bots' => array_intersect_key((array) config('bridge.quick_bots'), array_flip(Destinations::available())),
            'telegram_account' => $this->accountPayload($user->telegramAccount()->first()),
            'signal_account' => Destinations::enabled(Destinations::SIGNAL) ? app(SignalAccountManager::class)->status($user) : null,
            'whatsapp' => $identity ? [
                'id' => $identity->id,
                'phone' => $identity->phone_e164,
                'verified' => $identity->isVerified(),
                'verified_at' => $identity->verified_at?->toIso8601String(),
                'code_expires_at' => $identity->code_expires_at?->toIso8601String(),
                'window_open' => $identity->serviceWindowOpen(),
            ] : null,
            'bots' => $bots->map(fn ($b) => $this->botPayload($b)),
            'connection' => $conn ? [
                'id' => $conn->id,
                'status' => $conn->status->value,
                'version' => $conn->version,
                'activated_at' => $conn->activated_at?->toIso8601String(),
                'bot' => $this->botPayload($conn->telegramBot),
            ] : null,
            'consent' => $user->transfer_consent_at !== null,
        ]);
    }

    public function startPhoneVerification(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'regex:/^\+?[1-9]\d{7,14}$/']]);
        ['identity' => $identity, 'code' => $code] = $this->phones->start($request->user(), $data['phone']);
        $number = BusinessNumber::get();
        $text = "VERIFY {$code}";

        return response()->json([
            'code' => $code,
            'message' => $text,
            'expires_at' => $identity->code_expires_at->toIso8601String(),
            'wa_link' => $number ? "https://wa.me/{$number}?text=".rawurlencode($text) : null,
        ]);
    }

    public function removePhone(Request $request, int $id): JsonResponse
    {
        $identity = $request->user()->whatsappIdentities()->findOrFail($id);
        BridgeConnection::query()->where('whatsapp_identity_id', $identity->id)->whereIn('status', ['active', 'paused'])
            ->get()->each(fn ($c) => $this->connections->disconnect($c, $request->user(), 'phone_removed'));
        AuditLog::record('whatsapp.removed', $request->user(), $identity);
        $identity->delete();

        return response()->json(['ok' => true]);
    }

    public function addBot(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'platform' => ['sometimes', 'string', Rule::in(Destinations::available())],
        ], ['platform.in' => __('bridge.invalid_platform')]);
        $result = $this->bots->start($request->user(), $data['username'], $data['platform'] ?? null);

        return response()->json([
            'bot' => $this->botPayload($result['bot']),
            'code' => $result['code'],
            'probe_error' => $result['probe_error'],
            'bridge_bot_username' => config('bridge.telegram.bot_username'),
        ], 201);
    }

    public function showBot(Request $request, int $id): JsonResponse
    {
        return response()->json(['bot' => $this->botPayload($request->user()->telegramBots()->findOrFail($id))]);
    }

    public function verifyBotToken(Request $request, int $id): JsonResponse
    {
        $bot = $request->user()->telegramBots()->findOrFail($id);
        $data = $request->validate(['token' => ['required', 'string', 'max:100']]);
        $bot = $this->bots->verifyWithToken($bot, $data['token']);
        if ($bot->status !== BotStatus::Verified) {
            throw ValidationException::withMessages(['token' => __('bridge.bot_already_connected')]);
        }

        return response()->json(['bot' => $this->botPayload($bot)]);
    }

    public function testBot(Request $request, int $id): JsonResponse
    {
        $bot = $request->user()->telegramBots()->findOrFail($id);
        abort_unless($bot->isVerified(), 422, __('bridge.bot_not_verified'));
        if ($bot->telegram_account_id && ! $bot->telegramAccount?->isActive()) {
            throw ValidationException::withMessages(['telegram' => __('bridge.telegram_account_required')]);
        }
        if ($bot->platform === Destinations::SIGNAL && ! $bot->signalAccount?->isActive()) {
            throw ValidationException::withMessages(['signal' => __('bridge.signal_account_required')]);
        }
        $bot->update(['test_started_at' => now()]);
        try {
            Destinations::gateway($bot)->sendMessage($bot->address(), match (true) {
                $bot->platform === Destinations::SLACK => 'Hi', // a person greeting the Slack bot / agent in its DM
                $bot->platform === Destinations::SIGNAL => 'Hi', // a person greeting the contact on Signal
                (bool) $bot->telegram_account_id => '/start', // a normal user: /start is what any person sends first
                default => "/ping\nWhatsApp bridge connection test. Any reply confirms the connection.",
            });
        } catch (ProviderException $e) {
            $bot->update(['last_error' => $this->bots->compatibilityError($e), 'health_status' => 'down']);

            return response()->json(['bot' => $this->botPayload($bot->fresh()), 'error' => $bot->last_error], 422);
        }
        AuditLog::record('telegram.test_started', $request->user(), $bot);

        return response()->json(['bot' => $this->botPayload($bot), 'wait_seconds' => config('bridge.routing.test_reply_window_seconds')]);
    }

    public function removeBot(Request $request, int $id): JsonResponse
    {
        $bot = $request->user()->telegramBots()->findOrFail($id);
        $this->connections->disconnectBot($bot, $request->user(), 'bot_removed');
        $bot->update(['status' => BotStatus::Revoked]);
        AuditLog::record('telegram.removed', $request->user(), $bot);
        if ($bot->telegramAccount) {
            app(TelegramAccountManager::class)->syncAllowlist($bot->telegramAccount);
        }

        return response()->json(['ok' => true]);
    }

    public function activate(Request $request): JsonResponse
    {
        $data = $request->validate(['telegram_bot_id' => ['required', 'integer'], 'consent' => ['accepted']]);
        $user = $request->user();
        if (! $user->transfer_consent_at) {
            $user->forceFill(['transfer_consent_at' => now()])->save();
            AuditLog::record('privacy.transfer_consent', $user, $user);
        }
        $bot = $user->telegramBots()->findOrFail($data['telegram_bot_id']);
        $conn = $this->connections->activate($user, $bot);

        return response()->json(['connection' => ['id' => $conn->id, 'status' => $conn->status->value]]);
    }

    public function pause(Request $request): JsonResponse
    {
        return $this->mutate($request, fn ($c) => $this->connections->pause($c, $request->user()));
    }

    public function resume(Request $request): JsonResponse
    {
        return $this->mutate($request, fn ($c) => $this->connections->resume($c, $request->user()));
    }

    public function disconnect(Request $request): JsonResponse
    {
        return $this->mutate($request, fn ($c) => $this->connections->disconnect($c, $request->user()));
    }

    private function mutate(Request $request, callable $fn): JsonResponse
    {
        $conn = BridgeConnection::query()->where('user_id', $request->user()->id)
            ->whereIn('status', ['active', 'paused'])->latest('id')->firstOrFail();
        $conn = $fn($conn);

        return response()->json(['connection' => ['id' => $conn->id, 'status' => $conn->status->value]]);
    }

    private function accountPayload(?TelegramAccount $account): ?array
    {
        return $account ? [
            'status' => $account->status,
            'username' => $account->username,
            'display_name' => $account->display_name,
            'last_error' => $account->last_error,
        ] : null;
    }

    private function botPayload($bot): ?array
    {
        if (! $bot) {
            return null;
        }

        return [
            'id' => $bot->id,
            'platform' => $bot->platform,
            'username' => $bot->username,
            'telegram_id' => $bot->telegram_id,
            'status' => $bot->status->value,
            'verification_method' => $bot->verification_method,
            'verified_at' => $bot->verified_at?->toIso8601String(),
            'challenge_expires_at' => $bot->challenge_expires_at?->toIso8601String(),
            'health_status' => $bot->health_status,
            'last_seen_at' => $bot->last_seen_at?->toIso8601String(),
            'test_started_at' => $bot->test_started_at?->toIso8601String(),
            'test_passed_at' => $bot->test_passed_at?->toIso8601String(),
            'last_error' => $bot->last_error,
        ];
    }
}
