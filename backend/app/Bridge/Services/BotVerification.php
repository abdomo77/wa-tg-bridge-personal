<?php

namespace App\Bridge\Services;

use App\Bridge\Contracts\TelegramGateway;
use App\Bridge\Support\Destinations;
use App\Bridge\Support\ProviderException;
use App\Bridge\Support\SignalIds;
use App\Enums\BotStatus;
use App\Models\AuditLog;
use App\Models\BridgeConnection;
use App\Models\TelegramBot;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Proves that the user controls the destination bot WITHOUT asking for its token:
 *  1. The dashboard shows a secret challenge code (TGB-XXXXXXXX) to the user only.
 *  2. The bridge bot sends "/bridge_verify" to @username (this also proves bot-to-bot mode works one way).
 *  3. The user's bot must send a message containing the code back to the bridge bot.
 *  4. The signed Telegram update carries the immutable sender id (from.id), which we store.
 *
 * Limitation (documented): this proves control over the bot's *behaviour*, not legal ownership. A bot that
 * echoes arbitrary text typed by strangers could be claimed by someone who knows the code; the code is only
 * shown in the authenticated dashboard and expires quickly. The optional token check is a stronger proof.
 */
class BotVerification
{
    public const PATTERN = '/\bTGB-([A-Z0-9]{8})\b/';

    public function __construct(private readonly TelegramGateway $telegram) {}

    /**
     * @param  string  $platform  telegram|slack|signal: where the user wants their messages to go
     * @return array{bot: TelegramBot, code: ?string, probe_error: ?string}
     */
    public function start(User $user, string $username, ?string $platform = null): array
    {
        $username = TelegramBot::normalizeUsername($username);
        $platform ??= Destinations::available()[0] ?? Destinations::TELEGRAM;
        if (! Destinations::enabled($platform)) {
            throw ValidationException::withMessages(['platform' => __('bridge.destination_disabled')]);
        }
        if ($platform === Destinations::SLACK) {
            return $this->startForSlack($user, $username);
        }
        if ($platform === Destinations::SIGNAL) {
            return $this->startForSignal($user, $username);
        }
        if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{3,30}bot$/i', $username)) {
            throw ValidationException::withMessages(['username' => __('bridge.invalid_bot_username')]);
        }
        if (strcasecmp($username, (string) config('bridge.telegram.bot_username')) === 0) {
            throw ValidationException::withMessages(['username' => __('bridge.cannot_use_bridge_bot')]);
        }

        if (Destinations::telegramMode() === 'account') {
            return $this->startForAccount($user, $username);
        }

        $code = Codes::generate(8);
        $bot = TelegramBot::query()->updateOrCreate(
            ['user_id' => $user->id, 'username' => $username, 'status' => BotStatus::Pending],
            [
                'platform' => Destinations::TELEGRAM,
                'telegram_account_id' => null,
                'challenge_hash' => Codes::hash($code),
                'challenge_sent_at' => now(),
                'challenge_expires_at' => now()->addMinutes(config('bridge.routing.bot_challenge_ttl_minutes')),
                'last_error' => null,
            ],
        );

        $probeError = null;
        try {
            // Bot-to-bot messages are addressed by @username (Bot API 10.0).
            $this->telegram->sendMessage('@'.$username, "/bridge_verify\nWhatsApp bridge verification request. Reply with the TGB- code shown in the bridge dashboard.");
        } catch (ProviderException $e) {
            $probeError = $this->compatibilityError($e);
            $bot->update(['last_error' => $probeError]);
        }
        AuditLog::record('telegram.verification_started', $user, $bot, ['username' => $username]);

        return ['bot' => $bot, 'code' => 'TGB-'.$code, 'probe_error' => $probeError];
    }

    /**
     * Account mode: the user's OWN Telegram account talks to the bot like any person would, so no ownership
     * proof is needed (or possible): we only resolve the username to the bot's immutable id from that account.
     *
     * @return array{bot: TelegramBot, code: null, probe_error: ?string}
     */
    private function startForAccount(User $user, string $username): array
    {
        $account = $user->telegramAccount()->first();
        if (! $account?->isActive()) {
            throw ValidationException::withMessages(['username' => __('bridge.telegram_account_required')]);
        }
        try {
            $chat = Destinations::account($account)->getChat('@'.$username);
        } catch (ProviderException $e) {
            throw ValidationException::withMessages(['username' => $e->errorCode === 'chat_not_found'
                ? __('bridge.bot_not_found') : __('bridge.telegram_account_unavailable')]);
        }
        if (! ($chat['is_bot'] ?? false) || ! isset($chat['id'])) {
            throw ValidationException::withMessages(['username' => __('bridge.not_a_bot')]);
        }
        $bot = TelegramBot::query()->firstOrCreate(
            ['user_id' => $user->id, 'username' => $chat['username'] ?? $username, 'status' => BotStatus::Pending],
            ['platform' => Destinations::TELEGRAM, 'telegram_account_id' => $account->id],
        );
        $bot->forceFill(['platform' => Destinations::TELEGRAM, 'telegram_account_id' => $account->id]);
        $bot = DB::transaction(fn () => $this->markVerified($bot, (int) $chat['id'], 'user_account'));
        AuditLog::record('telegram.bot_linked_by_account', $user, $bot, ['username' => $bot->username]);
        app(TelegramAccountManager::class)->syncAllowlist($account);

        return ['bot' => $bot, 'code' => null, 'probe_error' => $bot->status === BotStatus::Verified ? null : $bot->last_error];
    }

    /**
     * Slack mode: the bridge's Slack member writes to the bot in a DM like any person in the workspace, so (as in
     * account mode) we only resolve the member id (U…) or name to the bot's immutable id and require a bot.
     *
     * @return array{bot: TelegramBot, code: null, probe_error: ?string}
     */
    private function startForSlack(User $user, string $nameOrId): array
    {
        if (! preg_match('/^[\p{L}\p{N}._\- ]{1,80}$/u', $nameOrId)) {
            throw ValidationException::withMessages(['username' => __('bridge.invalid_slack_bot')]);
        }
        try {
            $chat = Destinations::slack()->getChat($nameOrId);
        } catch (ProviderException $e) {
            throw ValidationException::withMessages(['username' => $e->errorCode === 'chat_not_found'
                ? __('bridge.slack_bot_not_found') : __('bridge.slack_unavailable')]);
        }
        if (! ($chat['is_bot'] ?? false) || ! isset($chat['id'])) {
            throw ValidationException::withMessages(['username' => __('bridge.not_a_bot')]);
        }
        $bot = TelegramBot::query()->firstOrCreate(
            ['user_id' => $user->id, 'username' => mb_substr((string) $chat['username'], 0, 64), 'status' => BotStatus::Pending],
            ['platform' => Destinations::SLACK],
        );
        $bot->forceFill(['platform' => Destinations::SLACK, 'telegram_account_id' => null]);
        $bot = DB::transaction(fn () => $this->markVerified($bot, (int) $chat['id'], 'slack'));
        AuditLog::record('slack.bot_linked', $user, $bot, ['username' => $bot->username]);

        return ['bot' => $bot, 'code' => null, 'probe_error' => $bot->status === BotStatus::Verified ? null : $bot->last_error];
    }

    /**
     * Signal mode: the owner's OWN Signal account writes to the number or username like any person would, so (as
     * in account mode) no ownership proof is needed. The input is resolved to the account's immutable ACI: only
     * that ACI is ever written to or read back.
     *
     * @return array{bot: TelegramBot, code: null, probe_error: ?string}
     */
    private function startForSignal(User $user, string $input): array
    {
        $account = $user->signalAccount()->first();
        if (! $account?->isActive()) {
            throw ValidationException::withMessages(['username' => __('bridge.signal_account_required')]);
        }
        $recipient = SignalIds::parseRecipient($input);
        if (! $recipient) {
            throw ValidationException::withMessages(['username' => __('bridge.invalid_signal_recipient')]);
        }
        try {
            $chat = Destinations::signal($account)->getChat($recipient['value']);
        } catch (ProviderException $e) {
            throw ValidationException::withMessages(['username' => $e->errorCode === 'chat_not_found'
                ? __('bridge.signal_recipient_not_found') : __('bridge.signal_unavailable')]);
        }
        if ($chat['aci'] === strtolower((string) $account->aci)) {
            throw ValidationException::withMessages(['username' => __('bridge.signal_cannot_be_self')]);
        }
        $bot = TelegramBot::query()->firstOrCreate(
            ['user_id' => $user->id, 'username' => $recipient['value'], 'status' => BotStatus::Pending],
            ['platform' => Destinations::SIGNAL, 'signal_account_id' => $account->id],
        );
        $bot->forceFill(['platform' => Destinations::SIGNAL, 'telegram_account_id' => null,
            'signal_account_id' => $account->id, 'signal_aci' => $chat['aci']]);
        $bot = DB::transaction(fn () => $this->markVerified($bot, (int) $chat['id'], 'signal'));
        AuditLog::record('signal.destination_linked', $user, $bot, ['recipient_type' => $recipient['type']]);

        return ['bot' => $bot, 'code' => null, 'probe_error' => $bot->status === BotStatus::Verified ? null : $bot->last_error];
    }

    /**
     * Called by the router for messages from bots that are not verified yet. Returns the verified bot or null.
     */
    public function attemptFromBotMessage(array $from, string $text): ?TelegramBot
    {
        if (! preg_match(self::PATTERN, strtoupper($text), $m)) {
            return null;
        }

        return DB::transaction(function () use ($m, $from) {
            $bot = TelegramBot::query()
                ->where('challenge_hash', Codes::hash($m[1]))
                ->where('status', BotStatus::Pending)
                ->where('challenge_expires_at', '>', now())
                ->lockForUpdate()->first();
            // The username comes from Telegram's own sender object (authenticated webhook), not from message text.
            if (! $bot || strcasecmp($bot->username, (string) ($from['username'] ?? '')) !== 0) {
                return null;
            }

            return $this->markVerified($bot, (int) $from['id'], 'challenge');
        });
    }

    /** Optional stronger proof: the user pastes the bot token once; it is used for one getMe call and never stored. */
    public function verifyWithToken(TelegramBot $bot, string $token): TelegramBot
    {
        try {
            $me = $this->telegram->getMeWithToken($token);
        } catch (ProviderException) {
            throw ValidationException::withMessages(['token' => __('bridge.invalid_token')]);
        }
        if (! ($me['is_bot'] ?? false) || strcasecmp($me['username'] ?? '', $bot->username) !== 0) {
            throw ValidationException::withMessages(['token' => __('bridge.token_username_mismatch')]);
        }

        return DB::transaction(fn () => $this->markVerified($bot, (int) $me['id'], 'token'));
    }

    private function markVerified(TelegramBot $bot, int $telegramId, string $method): TelegramBot
    {
        $bot->telegram_id = $telegramId;
        $takenElsewhere = BridgeConnection::query()->where('live_route_key', $bot->routeKey())
            ->where('user_id', '!=', $bot->user_id)->exists();
        if ($takenElsewhere) {
            $bot->update(['status' => BotStatus::Failed, 'last_error' => 'bot_already_connected']);
            AuditLog::record('telegram.verification_rejected_duplicate', null, $bot, [], $bot->user_id);

            return $bot;
        }
        $bot->forceFill([
            'telegram_id' => $telegramId,
            'status' => BotStatus::Verified,
            'verification_method' => $method,
            'verified_at' => now(),
            'challenge_hash' => null,
            'challenge_expires_at' => null,
            'last_seen_at' => now(),
            'health_status' => 'healthy',
            'last_error' => null,
            // A challenge round-trip proves bot-to-bot messaging works in both directions.
            'test_passed_at' => $method === 'challenge' ? now() : $bot->test_passed_at,
        ])->save();
        // Older verified records of the same bot for this user are superseded.
        TelegramBot::query()->where('user_id', $bot->user_id)->where('id', '!=', $bot->id)
            ->where('platform', $bot->platform)->where('telegram_id', $telegramId)->where('status', BotStatus::Verified)->update(['status' => BotStatus::Revoked]);
        AuditLog::record('telegram.verified', null, $bot, ['method' => $method], $bot->user_id);

        return $bot;
    }

    public function compatibilityError(ProviderException $e): string
    {
        return match ($e->errorCode) {
            'forbidden' => 'bot_to_bot_disabled',
            'chat_not_found' => 'bot_not_found_or_b2b_disabled',
            'rate_limited' => 'rate_limited',
            default => 'telegram_error',
        };
    }
}
