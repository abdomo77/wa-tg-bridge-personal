<?php

namespace App\Jobs;

use App\Bridge\Messages\SlackFormatter;
use App\Bridge\Providers\SlackUserGateway;
use App\Bridge\Support\Destinations;
use App\Bridge\Support\SlackIds;
use App\Models\WebhookEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Turns one Slack "message" event (a DM seen by the bridge member) into Bot-API-shaped messages for the router.
 *
 * Only messages written by a BOT (the destination agent) in a DM are eligible; the bridge member's own messages
 * and people writing to it are ignored. Because agents stream (post, then edit the same message), the content
 * is stashed per message ts and forwarded by FlushSlackMessage once it stopped changing.
 */
class ProcessSlackEvent implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(public readonly array $event, public readonly string $eventId, public readonly ?string $team = null, public readonly ?string $member = null) {}

    public function backoff(): array
    {
        return [2, 10, 30, 60];
    }

    public function handle(SlackFormatter $formatter): void
    {
        if (isset($this->team)) {
            $account = Destinations::slackConfig();
            if (($account['team_id'] ?? null) !== $this->team || ($account['user_id'] ?? null) !== $this->member) {
                WebhookEvent::mark('slack', $this->eventId, 'ignored');

                return;
            }
        }
        $outcome = Destinations::enabled(Destinations::SLACK) ? $this->process(Destinations::slack(), $formatter) : 'driver_disabled';
        WebhookEvent::mark('slack', $this->eventId, $outcome === 'queued' ? 'processed' : 'ignored');
    }

    private function process(SlackUserGateway $gateway, SlackFormatter $formatter): string
    {
        $e = $this->event;
        if (($e['channel_type'] ?? '') !== 'im' || empty($e['channel'])) {
            return 'not_dm';
        }
        $subtype = $e['subtype'] ?? null;
        $msg = match (true) {
            $subtype === 'message_changed' => $e['message'] ?? null,
            in_array($subtype, [null, 'bot_message', 'file_share', 'thread_broadcast', 'me_message'], true) => $e,
            default => null, // deletions, joins, replies-metadata, …
        };
        if (! is_array($msg) || empty($msg['ts']) || ($msg['subtype'] ?? null) === 'tombstone') {
            return 'unsupported';
        }
        $channel = (string) $e['channel'];
        $ts = (string) $msg['ts'];
        if (Cache::has("slack:flushed:{$channel}:{$ts}")) {
            return 'already_forwarded'; // a late edit after the reply settled: WhatsApp messages can't be edited
        }
        if ($subtype === 'message_changed') {
            if ((float) $ts < now()->subMinutes(10)->timestamp) {
                return 'old_edit'; // never re-forward an old reply when it is edited much later
            }
            if (isset($e['previous_message']) && $this->sameContent($e['previous_message'], $msg)) {
                return 'unchanged'; // reply counts, unfurls, …: nothing to forward
            }
        }
        // Ordering between the original event and its edits: the newest content wins, whatever order the
        // workers process the events in.
        $version = $this->tsValue($subtype === 'message_changed' ? ($msg['edited']['ts'] ?? $e['event_ts'] ?? $e['ts'] ?? $ts) : $ts);

        $sender = $msg['user'] ?? (isset($msg['bot_id']) ? $gateway->botUserId((string) $msg['bot_id']) : null);
        if (! $sender || $sender === $gateway->selfId()) {
            if ($sender && $subtype === null && ! isset($msg['bot_id']) && ! isset($msg['app_id']) && ! empty($msg['thread_ts'])) {
                $gateway->selectChat($channel, (string) $msg['thread_ts'], (string) ($msg['text'] ?? ''), $ts);
            }

            return 'self';
        }
        $info = $gateway->userInfo($sender);
        $isBot = isset($msg['bot_id']) || ($info['is_bot'] ?? false);
        if (! $isBot) {
            return 'not_bot'; // people writing to the bridge member are never forwarded (privacy)
        }

        if (isset($this->team) && ! $gateway->ownsDm($sender, $channel)) {
            return 'wrong_dm';
        }

        $text = (string) ($msg['text'] ?? '');
        if (trim($text) === '' && ! empty($msg['blocks'])) {
            $text = $formatter->textFromBlocks($msg['blocks']);
        }
        $text = trim($formatter->toWhatsApp($text, fn (string $id) => $gateway->userInfo($id)['profile']['display_name'] ?? $gateway->userInfo($id)['name'] ?? null));
        $files = array_values(array_filter($msg['files'] ?? [], fn ($f) => isset($f['id']) && ! in_array($f['mode'] ?? '', ['tombstone', 'hidden_by_limit'], true)));
        if ($text === '' && ! $files) {
            return 'empty'; // e.g. a streaming placeholder: its edits arrive as message_changed
        }

        $fromId = SlackIds::memberToInt($sender);
        $name = (string) ($info['name'] ?? $sender);
        $base = [
            'message_id' => SlackIds::tsToInt($ts),
            'date' => (int) $ts,
            'from' => ['id' => $fromId, 'is_bot' => true, 'first_name' => $name, 'username' => $name],
            'chat' => ['id' => $fromId, 'type' => 'private', 'username' => $name],
        ];
        $messages = $files ? [] : [$base + ['text' => $text]];
        foreach ($files as $i => $f) {
            $messages[] = array_merge($base, ['message_id' => $base['message_id'] + $i], $this->media($f), $i === 0 && $text !== '' ? ['caption' => $text] : []);
        }

        $key = "slack:pending:{$channel}:{$ts}";
        $seq = Cache::lock("slack:stash:{$channel}:{$ts}", 10)->block(5, function () use ($key, $version, $messages) {
            $current = Cache::get($key);
            $current = $current ? decrypt($current) : null;
            if ($current && $current['version'] >= $version) {
                return null; // an older event processed late: the stash already holds newer content
            }
            $seq = ($current['seq'] ?? 0) + 1;
            Cache::put($key, encrypt(['seq' => $seq, 'version' => $version, 'messages' => $messages, 'team' => $this->team ?? null, 'member' => $this->member ?? null]), now()->addHour());

            return $seq;
        });
        if ($seq === null) {
            return 'stale';
        }
        FlushSlackMessage::dispatch($channel, $ts, $seq, $this->eventId)
            ->delay(now()->addSeconds(max(0, (int) config('bridge.slack.settle_seconds'))));

        return 'queued';
    }

    private function tsValue(mixed $ts): int
    {
        return preg_match('/^\d{9,11}\.\d{6}$/', (string) $ts) ? SlackIds::tsToInt((string) $ts) : 0;
    }

    private function sameContent(array $a, array $b): bool
    {
        $files = fn (array $m) => array_map(fn ($f) => $f['id'] ?? null, $m['files'] ?? []);

        return ($a['text'] ?? '') === ($b['text'] ?? '') && ($a['blocks'] ?? []) == ($b['blocks'] ?? []) && $files($a) === $files($b);
    }

    /** Slack file -> Bot API media object (file_id = Slack file id, downloaded later by the gateway). */
    private function media(array $f): array
    {
        $mime = strtolower((string) ($f['mimetype'] ?? 'application/octet-stream'));
        $meta = ['file_id' => (string) $f['id'], 'file_size' => isset($f['size']) ? (int) $f['size'] : null, 'mime_type' => $mime];

        return match (true) {
            in_array($mime, ['image/jpeg', 'image/png'], true) => ['photo' => [$meta]],
            str_starts_with($mime, 'video/') => ['video' => $meta],
            in_array($mime, ['audio/ogg', 'audio/opus'], true) || ($f['subtype'] ?? '') === 'slack_audio' => ['voice' => $meta],
            str_starts_with($mime, 'audio/') => ['audio' => $meta + ['file_name' => $f['name'] ?? null]],
            default => ['document' => $meta + ['file_name' => $f['name'] ?? $f['title'] ?? null]],
        };
    }
}
