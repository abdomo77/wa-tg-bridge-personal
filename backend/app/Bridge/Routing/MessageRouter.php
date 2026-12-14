<?php

namespace App\Bridge\Routing;

use App\Bridge\Contracts\WhatsAppGateway;
use App\Bridge\Messages\NormalizedMessage;
use App\Bridge\Messages\TelegramNormalizer;
use App\Bridge\Messages\WhatsAppNormalizer;
use App\Bridge\Services\BotVerification;
use App\Bridge\Services\ConnectionManager;
use App\Bridge\Services\PhoneVerification;
use App\Bridge\Services\UsageService;
use App\Bridge\Services\WhatsAppNotifier;
use App\Bridge\Support\Destinations;
use App\Bridge\Support\ProviderException;
use App\Enums\BotStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Events\MessageEventUpdated;
use App\Jobs\ForwardToTelegram;
use App\Jobs\ForwardToWhatsApp;
use App\Models\BridgeConnection;
use App\Models\Conversation;
use App\Models\MessageEvent;
use App\Models\MessageMapping;
use App\Models\SystemSetting;
use App\Models\TelegramBot;
use App\Models\User;
use App\Models\WhatsappIdentity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Smart Message Routing Engine.
 *
 * Routing decisions use ONLY authenticated identifiers:
 *  - WhatsApp: the `from` wa_id inside a signature-verified Meta webhook.
 *  - Telegram: the immutable `from.id` inside a secret-token-verified Telegram update.
 * Usernames and message text are never used to pick a destination.
 */
class MessageRouter
{
    public function __construct(
        private readonly WhatsAppNormalizer $waNormalizer,
        private readonly TelegramNormalizer $tgNormalizer,
        private readonly PhoneVerification $phoneVerification,
        private readonly BotVerification $botVerification,
        private readonly ConnectionManager $connections,
        private readonly UsageService $usage,
        private readonly WhatsAppNotifier $notifier,
    ) {}

    /* ===================================================================== *
     *  WhatsApp -> Telegram
     * ===================================================================== */

    public function routeFromWhatsApp(array $message): RouteResult
    {
        $waId = (string) ($message['from'] ?? '');
        $wamid = (string) ($message['id'] ?? '');
        if ($waId === '' || $wamid === '') {
            return RouteResult::ignored('malformed');
        }

        $identity = WhatsappIdentity::query()->where('wa_id', $waId)->whereNotNull('verified_at')->first();

        // 1) Unknown sender: maybe a verification code, otherwise onboarding hint.
        if (! $identity) {
            $text = (string) ($message['text']['body'] ?? '');
            if ($verified = $this->phoneVerification->attempt($waId, $text)) {
                $this->notifier->notify($waId, 'verified', __('bridge.notice.verified', [], $verified->user->locale), 0, $wamid);

                return RouteResult::handled('phone_verified');
            }
            if (preg_match(PhoneVerification::PATTERN, $text)) {
                $this->notifier->notify($waId, 'bad-code', __('bridge.notice.invalid_code'), 60);

                return RouteResult::ignored('invalid_code');
            }

            return RouteResult::ignored('unknown_sender');
        }

        $identity->forceFill(['last_inbound_at' => now()])->save(); // reopens the 24h customer-service window
        $user = $identity->user;
        $locale = $user->locale;

        // 2) Platform / account state.
        if (SystemSetting::get('bridge.paused')) {
            $this->notifier->notify($waId, 'maintenance', SystemSetting::get('bridge.maintenance_message') ?: __('bridge.notice.maintenance', [], $locale), 1800);

            return RouteResult::ignored('maintenance');
        }

        // Messages that waited for the service window can go out now.
        $this->releaseHeld($user);

        // 3) Resolve the sender's live connection for THIS identity.
        $conn = BridgeConnection::query()->where('user_id', $user->id)
            ->where('whatsapp_identity_id', $identity->id)->whereIn('status', ['active', 'paused'])
            ->with('telegramBot')->first();
        if (! $conn) {
            $this->notifier->notify($waId, 'no-bot', __('bridge.notice.no_connection', ['url' => config('app.url')], $locale), 3600);

            return RouteResult::ignored('no_connection');
        }
        if (! $conn->isActive()) {
            $this->notifier->notify($waId, 'paused', __('bridge.notice.paused', [], $locale), 3600);

            return RouteResult::ignored('paused');
        }

        // 4) Per-user rate limit.
        $perMinute = (int) (SystemSetting::get('limits.user_messages_per_minute') ?? config('bridge.routing.max_user_messages_per_minute'));
        if (RateLimiter::tooManyAttempts("user-in:{$user->id}", $perMinute)) {
            $this->notifier->notify($waId, 'rate', __('bridge.notice.rate_limited', [], $locale), 60);

            return RouteResult::dropped($this->recordDropped($conn, MessageDirection::WhatsAppToTelegram, $this->waNormalizer->normalize($message), $wamid, 'rate_limited'));
        }
        RateLimiter::hit("user-in:{$user->id}", 60);

        $normalized = $this->waNormalizer->normalize($message);

        // 5) Record + dispatch. Conversation hop counter resets on every human message (loop guard).
        $conversation = $this->connections->conversationFor($conn);
        $conversation->forceFill(['last_inbound_at' => now(), 'replies_since_inbound' => 0])->save();

        $event = $this->createEvent($conn, $conversation, MessageDirection::WhatsAppToTelegram, $normalized, $wamid,
            isset($message['timestamp']) ? now()->setTimestamp((int) $message['timestamp']) : now());

        ForwardToTelegram::dispatch($event->id, $conn->id, $conn->version, $normalized->toArray());

        return RouteResult::queued($event);
    }

    /* ===================================================================== *
     *  Telegram -> WhatsApp
     * ===================================================================== */

    /**
     * @param  string  $space  where the update came from: "tgbot" (central bridge bot webhook), "tg:{account id}"
     *                         (a user's own Telegram account, signed by baileys-service) or "slack". Sender ids are
     *                         only unique inside their space.
     */
    public function routeFromTelegram(array $update, string $space = 'tgbot'): RouteResult
    {
        if (isset($update['message_reaction'])) {
            return $this->routeReactionFromTelegram($update['message_reaction'], $space);
        }
        $msg = $update['message'] ?? null;
        if (! $msg || ! isset($msg['from']['id'], $msg['chat']['id'])) {
            return RouteResult::ignored('unsupported_update');
        }
        $from = $msg['from'];
        $fromId = (int) $from['id'];

        // Loop guard #1: never process our own messages.
        if ($fromId === (int) config('bridge.telegram.bot_id')) {
            return RouteResult::ignored('self');
        }
        // Only bot-to-bot private chats are eligible. Humans writing to the bridge bot are ignored (privacy).
        if (! ($from['is_bot'] ?? false) || ($msg['chat']['type'] ?? '') !== 'private' || (int) $msg['chat']['id'] !== $fromId) {
            return RouteResult::ignored('not_bot_private_chat');
        }

        $text = (string) ($msg['text'] ?? $msg['caption'] ?? '');

        // Pending verification challenge? (central bridge bot only)
        if ($space === 'tgbot' && $text !== '' && ($verified = $this->botVerification->attemptFromBotMessage($from, $text))) {
            return RouteResult::handled($verified->status === BotStatus::Verified ? 'bot_verified' : 'bot_rejected');
        }

        // Resolve by immutable id through the unique live index => at most one connection per space.
        $conn = BridgeConnection::query()->where('live_route_key', Destinations::routeKey($space, $fromId))
            ->with(['telegramBot', 'whatsappIdentity', 'user'])->first();
        if (! $conn && $this->capturePreActivationTest($fromId, $space)) {
            return RouteResult::handled('test_passed');
        }
        if (! $conn || $conn->telegramBot?->telegram_id !== $fromId || $conn->telegramBot->status !== BotStatus::Verified) {
            Log::info('bridge.tg_unrouted', ['bot_id' => $fromId, 'space' => $space]);

            return RouteResult::ignored('unknown_bot');
        }
        $bot = $conn->telegramBot;
        $bot->forceFill(['last_seen_at' => now(), 'health_status' => 'healthy'])->save();

        // Connection test reply?
        if ($this->isTestReply($conn, $bot)) {
            $bot->forceFill(['test_passed_at' => now(), 'last_error' => null])->save();
            $this->createEvent($conn, $this->connections->conversationFor($conn), MessageDirection::TelegramToWhatsApp,
                $this->tgNormalizer->normalize($msg), (string) $msg['message_id'], now(), isTest: true)
                ->advanceTo(MessageStatus::Delivered, ['delivered_at' => now()]);

            return RouteResult::handled('test_passed');
        }

        $normalized = $this->tgNormalizer->normalize($msg);
        $sourceId = (string) $msg['message_id'];
        $user = $conn->user;

        if (! $conn->isActive() || SystemSetting::get('bridge.paused')) {
            return RouteResult::dropped($this->recordDropped($conn, MessageDirection::TelegramToWhatsApp, $normalized, $sourceId, 'connection_inactive'));
        }

        // Loop guard #2: per-bot rate and max replies per human message.
        $botLimit = (int) (SystemSetting::get('limits.bot_messages_per_minute') ?? config('bridge.routing.max_bot_messages_per_minute'));
        $limiterKey = 'bot-in:'.Destinations::routeKey($space, $fromId);
        if (RateLimiter::tooManyAttempts($limiterKey, $botLimit)) {
            return RouteResult::dropped($this->recordDropped($conn, MessageDirection::TelegramToWhatsApp, $normalized, $sourceId, 'bot_rate_limited'));
        }
        RateLimiter::hit($limiterKey, 60);

        $conversation = $this->connections->conversationFor($conn);
        $maxReplies = (int) (SystemSetting::get('limits.max_replies_per_inbound') ?? config('bridge.routing.max_replies_per_inbound'));
        $allowed = DB::transaction(function () use ($conversation, $maxReplies) {
            $c = Conversation::query()->lockForUpdate()->find($conversation->id);
            if ($c->replies_since_inbound >= $maxReplies) {
                return false;
            }
            $c->increment('replies_since_inbound');

            return true;
        });
        if (! $allowed) {
            return RouteResult::dropped($this->recordDropped($conn, MessageDirection::TelegramToWhatsApp, $normalized, $sourceId, 'loop_guard'));
        }


        $event = $this->createEvent($conn, $conversation, MessageDirection::TelegramToWhatsApp, $normalized, $sourceId,
            isset($msg['date']) ? now()->setTimestamp((int) $msg['date']) : now());

        // WhatsApp only allows free-form messages within 24h of the user's last message.
        if (! $conn->whatsappIdentity->serviceWindowOpen()) {
            $this->hold($event, $normalized, $conn);

            return RouteResult::held($event);
        }

        ForwardToWhatsApp::dispatch($event->id, $conn->id, $conn->version, $normalized->toArray());

        return RouteResult::queued($event);
    }

    /**
     * A bot reacted to a message in its chat with the bridge: mirror the reaction on the matching WhatsApp
     * message. Reactions are not logged as messages.
     *
     * @param  array  $r  Bot API MessageReactionUpdated
     */
    private function routeReactionFromTelegram(array $r, string $space): RouteResult
    {
        $botId = (int) ($r['user']['id'] ?? 0);
        if (! $botId || ! ($r['user']['is_bot'] ?? false) || ($r['chat']['type'] ?? '') !== 'private' || (int) ($r['chat']['id'] ?? 0) !== $botId) {
            return RouteResult::ignored('not_bot_private_chat');
        }
        $conn = BridgeConnection::query()->where('live_route_key', Destinations::routeKey($space, $botId))->with(['telegramBot', 'whatsappIdentity', 'user'])->first();
        if (! $conn || $conn->telegramBot?->telegram_id !== $botId || $conn->telegramBot->status !== BotStatus::Verified) {
            return RouteResult::ignored('unknown_bot');
        }
        if (! $conn->isActive() || SystemSetting::get('bridge.paused')) {
            return RouteResult::ignored('connection_inactive');
        }
        $emojis = array_values(array_filter(array_map(fn ($x) => ($x['type'] ?? '') === 'emoji' ? ($x['emoji'] ?? null) : null, $r['new_reaction'] ?? [])));
        if (! $emojis && ! empty($r['new_reaction'])) {
            return RouteResult::ignored('unsupported_reaction'); // custom emoji / paid star: WhatsApp has no equivalent
        }
        $mapping = MessageMapping::query()->where('conversation_id', $this->connections->conversationFor($conn)->id)
            ->where('tg_message_id', (int) ($r['message_id'] ?? 0))->latest('id')->first();
        if (! $mapping) {
            return RouteResult::ignored('unmapped_reaction');
        }
        $identity = $conn->whatsappIdentity;
        if (! $identity?->isVerified() || ! $identity->serviceWindowOpen()) {
            return RouteResult::ignored('window_closed');
        }
        // The WhatsApp message is ours when it carried a bot reply (TG -> WA), the user's when it was forwarded to the bot.
        $fromMe = MessageEvent::query()->whereKey($mapping->message_event_id)->value('direction') === MessageDirection::TelegramToWhatsApp;
        try {
            app(WhatsAppGateway::class)->sendReaction($identity->wa_id, $mapping->wa_message_id, $emojis[0] ?? '', $fromMe);
        } catch (ProviderException $e) {
            if ($e->retryable) {
                throw $e;
            }
            Log::warning('bridge.reaction_failed', ['connection' => $conn->id, 'code' => $e->errorCode]);

            return RouteResult::ignored('reaction_failed');
        }

        return RouteResult::handled('reaction_forwarded');
    }

    /* ===================================================================== */

    /**
     * A verified bot that is not connected yet may only answer a connection test. Nothing is forwarded.
     */
    private function capturePreActivationTest(int $fromId, string $space): bool
    {
        $bot = TelegramBot::query()->inSpace($space)->where('telegram_id', $fromId)->where('status', BotStatus::Verified)
            ->where('test_started_at', '>=', now()->subSeconds(config('bridge.routing.test_reply_window_seconds')))
            ->latest('test_started_at')->first();
        if (! $bot || ($bot->test_passed_at && $bot->test_passed_at->gte($bot->test_started_at))) {
            return false;
        }
        $bot->forceFill(['test_passed_at' => now(), 'last_seen_at' => now(), 'health_status' => 'healthy', 'last_error' => null])->save();

        return true;
    }

    private function isTestReply(BridgeConnection $conn, TelegramBot $bot): bool
    {
        if (! $bot->test_started_at || $bot->test_started_at->lt(now()->subSeconds(config('bridge.routing.test_reply_window_seconds')))) {
            return false;
        }
        if ($bot->test_passed_at && $bot->test_passed_at->gte($bot->test_started_at)) {
            return false;
        }
        // While active, a reply only counts as the test answer if the user didn't message the bot since the test began.
        $lastInbound = $this->connections->conversationFor($conn)->last_inbound_at;

        return ! $conn->isActive() || ! $lastInbound || $lastInbound->lt($bot->test_started_at);
    }

    public function createEvent(BridgeConnection $conn, Conversation $conversation, MessageDirection $direction, NormalizedMessage $m, string $sourceId, $receivedAt, bool $isTest = false): MessageEvent
    {
        $event = MessageEvent::query()->create([
            'correlation_id' => (string) Str::uuid(),
            'user_id' => $conn->user_id,
            'bridge_connection_id' => $conn->id,
            'conversation_id' => $conversation->id,
            'connection_version' => $conn->version,
            'direction' => $direction,
            'type' => $m->type,
            'status' => MessageStatus::Queued,
            'source_message_id' => $sourceId,
            'content' => $conn->user->store_message_content ? $m->loggableContent() : null,
            'is_test' => $isTest,
            'received_at' => $receivedAt,
        ]);
        MessageEventUpdated::dispatch($event);

        return $event;
    }

    private function recordDropped(BridgeConnection $conn, MessageDirection $direction, NormalizedMessage $m, string $sourceId, string $reason): MessageEvent
    {
        $event = $this->createEvent($conn, $this->connections->conversationFor($conn), $direction, $m, $sourceId, now());
        $event->update(['status' => MessageStatus::Dropped, 'error_code' => $reason]);
        MessageEventUpdated::dispatch($event);

        return $event;
    }

    private function hold(MessageEvent $event, NormalizedMessage $m, BridgeConnection $conn): void
    {
        $ttl = now()->addHours(config('bridge.routing.held_message_ttl_hours'));
        Cache::put("held:{$event->id}", encrypt($m->toArray()), $ttl);
        $event->update(['status' => MessageStatus::Held, 'error_code' => 'window_closed']);
        MessageEventUpdated::dispatch($event);

        $template = config('bridge.whatsapp.reengage_template');
        if ($template && config('bridge.whatsapp.driver') !== 'baileys' && Cache::add("reengage:{$conn->whatsapp_identity_id}", 1, now()->addHours(23))) {
            try {
                app(WhatsAppGateway::class)->sendTemplate(
                    $conn->whatsappIdentity->wa_id, $template, config('bridge.whatsapp.reengage_template_lang'), ['@'.$conn->telegramBot->username],
                );
                $this->usage->recordCost($conn->user_id, (int) config('bridge.costs.whatsapp_template_micros'));
            } catch (\Throwable $e) {
                Log::warning('bridge.reengage_failed', ['connection' => $conn->id]);
            }
        }
    }

    /** Dispatch held bot replies in original order once the user re-opens the window. */
    public function releaseHeld(User $user): int
    {
        $held = MessageEvent::query()->where('user_id', $user->id)->where('status', MessageStatus::Held)
            ->with('connection')->orderBy('id')->get();
        $count = 0;
        foreach ($held as $event) {
            $payload = Cache::pull("held:{$event->id}");
            $conn = $event->connection;
            if (! $payload || ! $conn || ! $conn->acceptsVersion((int) $event->connection_version)) {
                $event->update(['status' => MessageStatus::Dropped, 'error_code' => $payload ? 'connection_changed' : 'hold_expired']);

                continue;
            }
            $event->update(['status' => MessageStatus::Queued, 'error_code' => null]);
            ForwardToWhatsApp::dispatch($event->id, $conn->id, (int) $event->connection_version, decrypt($payload));
            $count++;
        }

        return $count;
    }
}
