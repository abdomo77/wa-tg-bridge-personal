<?php

namespace App\Bridge\Signal;

use App\Bridge\Routing\MessageRouter;
use App\Bridge\Support\Destinations;
use App\Bridge\Support\SignalIds;
use App\Models\SignalAccount;
use App\Models\WebhookEvent;

/**
 * Turns one envelope received by a user's Signal account into Bot-API-shaped updates for the router (space
 * "signal:{account id}"), exactly like a reply of the user's Telegram or Slack destination.
 *
 * The account is the user's PERSONAL Signal: only direct data messages from one of its verified destinations
 * (matched by ACI) are read. Groups, other contacts, receipts, typing, stories and sync messages (what the user
 * typed on their own phone) are dropped without being stored.
 */
class SignalInbound
{
    public function __construct(private readonly MessageRouter $router) {}

    /** Filters and routes one envelope (used inline by tests; the listener splits accept() and route()). */
    public function handle(string $accountId, array $envelope): string
    {
        $accepted = $this->accept($accountId, $envelope);

        return is_string($accepted) && str_contains($accepted, ':') ? $this->route($accountId, $envelope) : $accepted;
    }

    /**
     * Cheap checks done by the listener BEFORE anything is queued, so other people's messages never reach the database queue.
     * Returns the dedupe key ("{account}:{sender}:{timestamp}", claimed) or the reason the envelope was dropped.
     */
    public function accept(string $accountId, array $envelope): string
    {
        [$account, $source, $timestamp, $reason] = $this->inspect($accountId, $envelope);
        if ($reason) {
            return $reason;
        }
        $key = $account->id.':'.$source.':'.$timestamp;
        if (! WebhookEvent::claim('signal', $key, isset($envelope['dataMessage']['reaction']) ? 'reaction' : 'message')) {
            return 'duplicate';
        }

        return $key;
    }

    /** Runs in the queue (ProcessSignalEvent): routes an envelope accept() let through. */
    public function route(string $accountId, array $envelope): string
    {
        [$account, $source, $timestamp, $reason] = $this->inspect($accountId, $envelope);
        if ($reason) {
            return $reason; // e.g. the destination was removed meanwhile
        }
        if (! $account->last_seen_at || $account->last_seen_at->lt(now()->subMinutes(5))) {
            $account->forceFill(['last_seen_at' => now()])->save();
        }
        $outcome = $this->process($account, $source, $timestamp, $envelope['dataMessage'], (string) ($envelope['sourceName'] ?? ''));
        WebhookEvent::mark('signal', $account->id.':'.$source.':'.$timestamp,
            in_array($outcome, ['queued', 'handled', 'held', 'dropped'], true) ? 'processed' : 'ignored');

        return $outcome;
    }

    /** @return array{0: ?SignalAccount, 1: string, 2: int, 3: ?string} account, sender ACI, timestamp, drop reason */
    private function inspect(string $accountId, array $envelope): array
    {
        $data = $envelope['dataMessage'] ?? null;
        $source = strtolower((string) ($envelope['sourceUuid'] ?? ''));
        $timestamp = (int) ($data['timestamp'] ?? $envelope['timestamp'] ?? 0);
        if (! is_array($data) || ! SignalIds::validAci($source) || $timestamp <= 0) {
            return [null, $source, $timestamp, 'not_a_message']; // receipts, typing, sync: no database lookup
        }
        $account = SignalAccount::query()->where('status', 'active')
            ->where(fn ($q) => $q->where('number', $accountId)->orWhere('aci', strtolower($accountId)))->first();
        $reason = match (true) {
            ! $account => 'unknown_account',
            isset($data['groupInfo']) || isset($data['groupV2']) => 'group',
            $source === strtolower((string) $account->aci) || ! in_array($source, $account->destinationAcis(), true) => 'unknown_sender',
            default => null,
        };

        return [$account, $source, $timestamp, $reason];
    }

    private function process(SignalAccount $account, string $source, int $timestamp, array $data, string $name): string
    {
        $space = 'signal:'.$account->id;
        $destId = SignalIds::aciToInt($source);

        if (isset($data['reaction']['targetSentTimestamp'])) {
            $r = $data['reaction'];

            return $this->router->routeFromTelegram(['update_id' => $timestamp, 'message_reaction' => [
                'chat' => ['id' => $destId, 'type' => 'private'],
                'user' => ['id' => $destId, 'is_bot' => true],
                'message_id' => (int) $r['targetSentTimestamp'],
                'date' => intdiv($timestamp, 1000),
                'new_reaction' => ($r['isRemove'] ?? false) || ($r['emoji'] ?? '') === '' ? [] : [['type' => 'emoji', 'emoji' => $r['emoji']]],
            ]], $space)->outcome;
        }
        if (isset($data['remoteDelete'])) {
            return 'unsupported';
        }

        $gateway = Destinations::signal($account);
        $gateway->rememberAuthor($timestamp, $source); // a WhatsApp reply quoting this message quotes it on Signal

        $text = trim((string) ($data['message'] ?? ''));
        $files = array_values(array_filter((array) ($data['attachments'] ?? []), fn ($a) => is_array($a) && ! empty($a['id'])));
        if ($text === '' && ! $files) {
            return 'empty';
        }
        $base = [
            'message_id' => $timestamp,
            'date' => intdiv($timestamp, 1000),
            'from' => ['id' => $destId, 'is_bot' => true, 'first_name' => $name !== '' ? $name : 'Signal'],
            'chat' => ['id' => $destId, 'type' => 'private'],
        ];
        if (isset($data['quote']['id'])) {
            $base['reply_to_message'] = ['message_id' => (int) $data['quote']['id']];
        }
        $messages = $files ? [] : [$base + ['text' => $text]];
        foreach ($files as $i => $file) {
            $messages[] = array_merge($base, ['message_id' => $timestamp + $i], $this->media($source, $file),
                $i === 0 && $text !== '' ? ['caption' => $text] : []);
        }

        $outcome = 'ignored';
        foreach ($messages as $message) {
            $outcome = $this->router->routeFromTelegram(['update_id' => $message['message_id'], 'message' => $message], $space)->outcome;
        }

        return $outcome;
    }

    /** Describes a Signal attachment as a Bot API media object; SignalGateway::downloadFile fetches it later. */
    private function media(string $source, array $a): array
    {
        $mime = strtolower((string) ($a['contentType'] ?? '') ?: 'application/octet-stream');
        $name = $a['filename'] ?? null;
        $meta = [
            'file_id' => implode('|', [$source, $a['id'], $mime, rawurlencode((string) $name)]),
            'file_size' => (int) ($a['size'] ?? 0),
            'mime_type' => $mime,
        ];

        return match (true) {
            (bool) ($a['isVoiceNote'] ?? false) => ['voice' => $meta],
            in_array($mime, ['image/jpeg', 'image/png'], true) => ['photo' => [$meta]],
            str_starts_with($mime, 'video/') => ['video' => $meta + ['file_name' => $name]],
            str_starts_with($mime, 'audio/') => ['audio' => $meta + ['file_name' => $name]],
            default => ['document' => $meta + ['file_name' => $name ?? 'attachment']],
        };
    }
}
