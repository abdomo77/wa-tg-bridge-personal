<?php

namespace Tests\Feature\Bridge;

use App\Bridge\Services\SignalAccountManager;
use App\Bridge\Signal\SignalEventStream;
use App\Bridge\Support\SignalIds;
use App\Enums\BotStatus;
use App\Jobs\FinishSignalLink;
use App\Models\BridgeConnection;
use App\Models\MessageMapping;
use App\Models\SignalAccount;
use App\Models\TelegramBot;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsappIdentity;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeProviders;
use Tests\TestCase;

/**
 * Signal destination: the owner's own Signal account (a linked device of signal-cli) writes to a number or
 * username and the replies come back over the daemon's event stream. signal-cli's JSON-RPC is MOCKED at HTTP
 * level; live linking and delivery need a real daemon and are not covered here.
 */
class SignalDriverTest extends TestCase
{
    use FakeProviders, RefreshDatabase;

    private const AGENT_NUMBER = '+201555000000';

    private const AGENT_ACI = 'aaaaaaaa-1111-4111-8111-000000000001';

    private const FRIEND_ACI = 'bbbbbbbb-2222-4222-8222-000000000002';

    /** Accounts finishLink hands out, in order: [number, aci] */
    private array $linkQueue = [];

    private int $signalTs = 1_765_000_000_000;

    /** method => fn(array $params) => ?array JSON-RPC response */
    private array $rpcOverrides = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeProviders();
        config(['bridge.signal.enabled' => true, 'bridge.signal.url' => 'http://signal.test:8080']);
        $this->providerOverrides['other'] = fn (Request $r) => str_contains($r->url(), 'signal.test') ? $this->fakeSignal($r) : null;
    }

    private function fakeSignal(Request $request)
    {
        $body = $request->data();
        $method = $body['method'];
        $params = $body['params'] ?? [];
        if (isset($this->rpcOverrides[$method]) && ($res = ($this->rpcOverrides[$method])($params))) {
            return Http::response($res + ['jsonrpc' => '2.0', 'id' => $body['id']]);
        }
        $result = match ($method) {
            'startLink' => ['deviceLinkUri' => 'sgnl://linkdevice?uuid='.uniqid().'&pub_key=x'],
            'finishLink' => (fn ($a) => ['number' => $a[0], 'aci' => $a[1]])(array_shift($this->linkQueue) ?? ['+201000000099', 'cccccccc-3333-4333-8333-000000000099']),
            'getUserStatus' => [[
                'recipient' => $params['recipient'][0] ?? null, 'username' => $params['username'][0] ?? null,
                'uuid' => in_array(self::AGENT_NUMBER, $params['recipient'] ?? [], true) || in_array('agent.01', $params['username'] ?? [], true) ? self::AGENT_ACI
                    : (in_array('+201000000001', $params['recipient'] ?? [], true) ? 'dddddddd-4444-4444-8444-000000000001' : null),
                'isRegistered' => true,
            ]],
            'send' => ['timestamp' => ++$this->signalTs, 'results' => [['recipientAddress' => ['uuid' => $params['recipient'][0]], 'type' => 'SUCCESS']]],
            'getAttachment' => ['data' => base64_encode('SIGNALIMAGEBYTES')],
            default => null,
        };

        return Http::response(['jsonrpc' => '2.0', 'result' => $result, 'id' => $body['id']]);
    }

    /** @return list<array{method: string, params: array}> */
    private function rpcCalls(?string $method = null): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_contains($r->url(), 'signal.test'))
            ->map(fn (Request $r) => ['method' => $r->data()['method'], 'params' => $r->data()['params'] ?? []])
            ->filter(fn ($c) => $method === null || $c['method'] === $method)->values()->all();
    }

    private function verifiedUser(string $waId = '201000000009'): User
    {
        $user = User::factory()->create(['transfer_consent_at' => now()]);
        WhatsappIdentity::query()->create(['user_id' => $user->id, 'phone_e164' => '+'.$waId, 'wa_id' => $waId, 'verified_at' => now(), 'last_inbound_at' => now()]);

        return $user;
    }

    /** Shows the QR code; the (sync) queue runs FinishSignalLink, as if the user scanned it at once. */
    private function linkSignal(User $user, string $number, string $aci): void
    {
        $this->linkQueue[] = [$number, $aci];
        $this->actingAs($user)->postJson('/api/signal/account/link', ['consent' => true])->assertOk();
    }

    private function bridged(string $waId, string $number, string $aci): User
    {
        $user = $this->verifiedUser($waId);
        $this->linkSignal($user, $number, $aci);
        $botId = $this->postJson('/api/telegram/bots', ['username' => self::AGENT_NUMBER, 'platform' => 'signal'])->assertCreated()->json('bot.id');
        TelegramBot::query()->whereKey($botId)->update(['test_passed_at' => now()]);
        $this->postJson('/api/bridge/activate', ['telegram_bot_id' => $botId, 'consent' => true])->assertSuccessful();

        return $user;
    }

    /** Signal message id (sent timestamp) the bridge recorded for a WhatsApp message. */
    private function signalIdOf(string $wamid): int
    {
        return (int) MessageMapping::query()->where('wa_message_id', $wamid)->value('tg_message_id');
    }

    /** An event as signal-cli's /api/v1/events delivers it. */
    private function event(string $account, array $envelope): string
    {
        return app(SignalEventStream::class)->handleData(json_encode(['account' => $account, 'envelope' => $envelope]));
    }

    private function agentSays(string $account, array $dataMessage, string $from = self::AGENT_ACI): string
    {
        $ts = $dataMessage['timestamp'] ?? ++$this->signalTs;

        return $this->event($account, ['sourceUuid' => $from, 'sourceNumber' => self::AGENT_NUMBER, 'sourceName' => 'Agent',
            'timestamp' => $ts, 'dataMessage' => $dataMessage + ['timestamp' => $ts]]);
    }

    /* --------------------------------------------------------------------- */

    public function test_signal_is_offered_only_when_enabled(): void
    {
        $this->actingAs($this->verifiedUser());
        $this->assertSame(['telegram', 'signal'], $this->getJson('/api/bridge')->json('destinations'));

        config(['bridge.signal.enabled' => false]);
        $this->assertSame(['telegram'], $this->getJson('/api/bridge')->json('destinations'));
        $this->getJson('/api/signal/account')->assertNotFound();
    }

    public function test_linking_shows_a_qr_code_and_stores_the_scanned_account(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user)->postJson('/api/signal/account/link')->assertStatus(422); // consent required

        // While the QR code waits (the job runs in the background in production).
        Bus::fake([FinishSignalLink::class]);
        $res = $this->postJson('/api/signal/account/link', ['consent' => true])->assertOk();
        $this->assertSame('pending', $res->json('account.status'));
        $this->assertStringStartsWith('sgnl://linkdevice?', $uri = $res->json('account.link_uri'));
        Bus::assertDispatched(FinishSignalLink::class, fn ($job) => $job->uri === $uri);

        // Nobody scanned it in time.
        $this->rpcOverrides['finishLink'] = fn () => ['error' => ['code' => -1, 'message' => 'Link request expired']];
        (new FinishSignalLink(SignalAccount::query()->sole()->id, $uri))->handle(app(SignalAccountManager::class));
        $this->assertSame(['expired', 'signal_link_expired'], [$this->getJson('/api/signal/account')->json('account.status'), SignalAccount::query()->sole()->last_error]);

        unset($this->rpcOverrides['finishLink']);
        $this->linkQueue[] = ['+201111111111', 'EEEEEEEE-5555-4555-8555-000000000005'];
        $uri = $this->postJson('/api/signal/account/link', ['consent' => true])->assertOk()->json('account.link_uri');
        (new FinishSignalLink(SignalAccount::query()->sole()->id, $uri))->handle(app(SignalAccountManager::class));
        $account = SignalAccount::query()->sole();
        $this->assertNotNull(Cache::get(SignalEventStream::ACCOUNTS_VERSION_KEY)); // the listener reconnects to stream it
        $this->assertSame(['active', '+201111111111', 'eeeeeeee-5555-4555-8555-000000000005', null], [$account->status, $account->number, $account->aci, $account->device_link_uri]);
        $this->assertSame(['active', '+201111111111'], [$this->getJson('/api/signal/account')->json('account.status'), $this->getJson('/api/bridge')->json('signal_account.number')]);
        $this->assertSame('Personal Bridge', $this->rpcCalls('finishLink')[1]['params']['deviceName']);

        $this->postJson('/api/signal/account/link', ['consent' => true])->assertStatus(422); // already linked
    }

    public function test_a_destination_is_resolved_to_its_aci_and_never_to_the_user_themself(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user)->postJson('/api/telegram/bots', ['username' => self::AGENT_NUMBER, 'platform' => 'signal'])
            ->assertStatus(422)->assertJsonValidationErrors('username'); // link Signal first
        $this->linkSignal($user, '+201000000001', 'dddddddd-4444-4444-8444-000000000001');

        $this->postJson('/api/telegram/bots', ['username' => 'not a number', 'platform' => 'signal'])->assertStatus(422);
        $this->postJson('/api/telegram/bots', ['username' => '+201999999999', 'platform' => 'signal'])->assertStatus(422); // not on Signal
        $this->postJson('/api/telegram/bots', ['username' => '+20 100 000 0001', 'platform' => 'signal'])->assertStatus(422); // own account

        $bot = TelegramBot::query()->find($this->postJson('/api/telegram/bots', ['username' => '+20 155 500 0000', 'platform' => 'signal'])->assertCreated()->json('bot.id'));
        $this->assertSame([BotStatus::Verified, 'signal', self::AGENT_NUMBER, self::AGENT_ACI, SignalIds::aciToInt(self::AGENT_ACI)],
            [$bot->status, $bot->platform, $bot->username, $bot->signal_aci, $bot->telegram_id]);
        $this->assertSame([], $this->rpcCalls('send')); // nothing is sent just to link it

        $byUsername = TelegramBot::query()->find($this->postJson('/api/telegram/bots', ['username' => '@Agent.01', 'platform' => 'signal'])->assertCreated()->json('bot.id'));
        $this->assertSame(['agent.01', self::AGENT_ACI], [$byUsername->username, $byUsername->signal_aci]);
    }

    public function test_test_reply_activation_and_round_trip_with_quotes(): void
    {
        $user = $this->verifiedUser('201000000001');
        $this->linkSignal($user, '+201111111111', 'eeeeeeee-5555-4555-8555-000000000005');
        $botId = $this->postJson('/api/telegram/bots', ['username' => self::AGENT_NUMBER, 'platform' => 'signal'])->json('bot.id');

        $this->postJson("/api/telegram/bots/{$botId}/test")->assertOk();
        $first = $this->rpcCalls('send')[0]['params'];
        $this->assertSame(['+201111111111', [self::AGENT_ACI], 'Hi'], [$first['account'], $first['recipient'], $first['message']]);
        $this->agentSays('+201111111111', ['message' => 'Hello!']);
        $this->assertNotNull(TelegramBot::query()->find($botId)->test_passed_at);
        $this->assertSame([], $this->whatsappSends()); // the test reply is not forwarded

        $this->postJson('/api/bridge/activate', ['telegram_bot_id' => $botId, 'consent' => true])->assertSuccessful();
        $this->postWhatsApp([$this->waMessage('201000000001', 'What is 2+2?', 'wamid.Q1')])->assertOk();
        $sent = $this->rpcCalls('send')[1]['params'];
        $this->assertSame([[self::AGENT_ACI], 'What is 2+2?'], [$sent['recipient'], $sent['message']]);

        // The agent quotes our message: the WhatsApp reply quotes the user's original.
        $this->agentSays('+201111111111', ['message' => 'It is 4.', 'quote' => ['id' => $this->signalIdOf('wamid.Q1'), 'authorUuid' => 'eeeeeeee-5555-4555-8555-000000000005']]);
        $wa = $this->whatsappSends()[0];
        $this->assertSame(['201000000001', 'It is 4.', 'wamid.Q1'], [$wa['to'], $wa['text']['body'], $wa['context']['message_id'] ?? null]);

        // A WhatsApp reply to the agent's message quotes it on Signal, with the agent as author.
        $agentMsg = MessageMapping::query()->latest('id')->first();
        [$agentTs, $waOut] = [(int) $agentMsg->tg_message_id, $agentMsg->wa_message_id];
        $this->postWhatsApp([$this->waMessage('201000000001', 'Thanks', null, ['context' => ['id' => $waOut]])])->assertOk();
        $last = collect($this->rpcCalls('send'))->last()['params'];
        $this->assertSame([$agentTs, self::AGENT_ACI], [$last['quoteTimestamp'] ?? null, $last['quoteAuthor'] ?? null]);
    }

    public function test_only_direct_messages_from_the_destination_are_ever_read(): void
    {
        $this->bridged('201000000001', '+201111111111', 'eeeeeeee-5555-4555-8555-000000000005');
        $account = '+201111111111';
        $this->assertSame('unknown_sender', $this->agentSays($account, ['message' => 'hey, dinner tonight?'], self::FRIEND_ACI));
        $this->assertSame('group', $this->agentSays($account, ['message' => 'group chat', 'groupInfo' => ['groupId' => 'abc', 'type' => 'DELIVER']]));
        $this->assertSame('not_a_message', $this->event($account, ['sourceUuid' => 'eeeeeeee-5555-4555-8555-000000000005', 'timestamp' => 1,
            'syncMessage' => ['sentMessage' => ['destinationUuid' => self::AGENT_ACI, 'message' => 'typed on my phone']]]));
        $this->assertSame('not_a_message', $this->event($account, ['sourceUuid' => self::AGENT_ACI, 'timestamp' => 2, 'receiptMessage' => ['isRead' => true]]));
        $this->assertSame('unknown_account', $this->agentSays('+209999999999', ['message' => 'other account']));
        $this->assertSame('invalid', app(SignalEventStream::class)->handleData('{"exception":{"message":"boom"}}'));

        $this->assertSame([], $this->whatsappSends());
        $this->assertSame(0, WebhookEvent::query()->count()); // nothing about them is stored
    }

    public function test_each_message_is_forwarded_once_and_attachments_arrive_as_media(): void
    {
        $this->bridged('201000000001', '+201111111111', 'eeeeeeee-5555-4555-8555-000000000005');
        $msg = ['timestamp' => 1_765_100_000_000, 'message' => 'Here is the chart', 'attachments' => [
            ['id' => 'att123', 'contentType' => 'image/jpeg', 'filename' => null, 'size' => 16, 'isVoiceNote' => false],
        ]];
        $this->agentSays('+201111111111', $msg);
        $this->assertSame('duplicate', $this->agentSays('+201111111111', $msg)); // replayed after a reconnect

        $this->assertSame([['id' => 'att123', 'recipient' => self::AGENT_ACI, 'account' => '+201111111111']], array_column($this->rpcCalls('getAttachment'), 'params'));
        $this->assertCount(1, $this->whatsappSends());
        $this->assertSame(['image', 'Here is the chart'], [$this->whatsappSends()[0]['type'], $this->whatsappSends()[0]['image']['caption'] ?? null]);
    }

    public function test_whatsapp_media_is_sent_to_signal_as_a_data_uri(): void
    {
        $this->bridged('201000000001', '+201111111111', 'eeeeeeee-5555-4555-8555-000000000005');
        $this->postWhatsApp([$this->waMessage('201000000001', '', null, ['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg', 'caption' => 'look']])])->assertOk();

        $params = collect($this->rpcCalls('send'))->last()['params'];
        $this->assertSame('look', $params['message']);
        $this->assertSame('data:image/jpeg;filename=photo.jpeg;base64,'.base64_encode('WAMEDIABYTES'), $params['attachments'][0]);
    }

    public function test_removing_the_linked_device_pauses_the_bridge(): void
    {
        $user = $this->bridged('201000000001', '+201111111111', 'eeeeeeee-5555-4555-8555-000000000005');
        $this->rpcOverrides['send'] = fn () => ['error' => ['code' => -1, 'message' => 'Authorization failed!']];
        $this->postWhatsApp([$this->waMessage('201000000001', 'Hello?')])->assertOk();

        $this->assertSame('revoked', $user->signalAccount()->first()->status);
        $this->assertSame('paused', BridgeConnection::query()->sole()->status->value);
        $this->assertStringContainsString('Signal', collect($this->whatsappSends())->pluck('text.body')->implode(' '));
    }

    public function test_unlinking_deletes_the_keys_and_revokes_the_destinations(): void
    {
        $user = $this->bridged('201000000001', '+201111111111', 'eeeeeeee-5555-4555-8555-000000000005');
        $this->actingAs($user)->deleteJson('/api/signal/account')->assertOk();

        $this->assertSame([['ignoreRegistered' => true, 'account' => '+201111111111']], array_column($this->rpcCalls('deleteLocalAccountData'), 'params'));
        $this->assertSame(0, SignalAccount::query()->count());
        $this->assertSame(BotStatus::Revoked, TelegramBot::query()->sole()->status);
        $this->assertSame('disconnected', BridgeConnection::query()->sole()->status->value);
    }

    public function test_accounts_no_bridge_user_owns_are_swept_from_signal_cli(): void
    {
        $this->linkSignal($this->verifiedUser(), '+201111111111', 'eeeeeeee-5555-4555-8555-000000000005');
        SignalAccount::query()->update(['updated_at' => now()->subHour()]);
        $this->rpcOverrides['listAccounts'] = fn () => ['result' => [
            ['number' => '+201111111111', 'aci' => 'eeeeeeee-5555-4555-8555-000000000005'],
            ['number' => '+201222222222', 'aci' => 'eeeeeeee-5555-4555-8555-000000000005'], // same user, new number
            ['number' => '+201999999999', 'aci' => 'ffffffff-6666-4666-8666-000000000006'], // scanned too late
        ]];

        $this->artisan('bridge:signal-sweep')->assertSuccessful();
        $this->assertSame([['account' => '+201999999999', 'ignoreRegistered' => true]], array_column($this->rpcCalls('deleteLocalAccountData'), 'params'));

        // While a link may still be completing, nothing is touched.
        SignalAccount::query()->update(['status' => 'expired', 'updated_at' => now()]);
        $this->artisan('bridge:signal-sweep')->assertSuccessful();
        $this->assertCount(1, $this->rpcCalls('deleteLocalAccountData'));
    }

    public function test_old_signal_attachments_are_pruned(): void
    {
        $dir = sys_get_temp_dir().'/signal-test-'.uniqid();
        mkdir($dir.'/attachments', 0700, true);
        config(['bridge.signal.data_dir' => $dir]);
        touch($old = $dir.'/attachments/old.jpg', now()->subHours(73)->timestamp);
        touch($new = $dir.'/attachments/new.jpg');

        $this->artisan('bridge:prune')->assertSuccessful();
        $this->assertSame([false, true], [file_exists($old), file_exists($new)]);
        unlink($new);
        rmdir($dir.'/attachments');
        rmdir($dir);
    }

    public function test_the_event_stream_is_parsed_and_resumed_from_the_last_id(): void
    {
        $this->bridged('201000000001', '+201111111111', 'eeeeeeee-5555-4555-8555-000000000005');
        $data = json_encode(['account' => '+201111111111', 'envelope' => ['sourceUuid' => self::AGENT_ACI, 'timestamp' => 1_765_200_000_000,
            'dataMessage' => ['timestamp' => 1_765_200_000_000, 'message' => 'streamed']]]);
        $stream = Utils::streamFor(":\n\nid:1765-7\r\nevent:receive\r\ndata:{$data}\r\n\r\n:\n\n");

        $this->assertSame(1, app(SignalEventStream::class)->consume($stream, fn () => false));
        $this->assertSame('1765-7', Cache::get(SignalEventStream::LAST_ID_KEY));
        $this->assertSame('streamed', $this->whatsappSends()[0]['text']['body']);
    }
}
