<?php

namespace Tests\Feature\Bridge;

use App\Bridge\Routing\MessageRouter;
use App\Bridge\Support\SlackIds;
use App\Enums\BotStatus;
use App\Jobs\FlushSlackMessage;
use App\Models\TelegramBot;
use App\Models\User;
use App\Models\WhatsappIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeProviders;
use Tests\TestCase;

/**
 * TELEGRAM_DRIVER=slack: a Slack member (user token) talks to a Slack bot / AI agent in a DM, and the agent's
 * replies come back through the Events API. Slack is MOCKED at HTTP level here; live delivery needs a real
 * workspace, token and Event Subscriptions and is not covered by these tests.
 */
class SlackDriverTest extends TestCase
{
    use FakeProviders, RefreshDatabase;

    private int $helperbot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeProviders();
        $this->useSlackDriver();
        $this->helperbot = SlackIds::memberToInt('U0TESTBOTS');
    }

    private function verifiedUser(): User
    {
        $user = User::factory()->create(['transfer_consent_at' => now()]);
        WhatsappIdentity::query()->create(['user_id' => $user->id, 'phone_e164' => '+201000000009', 'wa_id' => '201000000009', 'verified_at' => now(), 'last_inbound_at' => now()]);

        return $user;
    }

    public function test_owner_can_link_a_private_slack_account_without_telegram_and_unlink_it(): void
    {
        config(['bridge.slack.user_token' => null, 'bridge.slack.signing_secret' => null]);
        $owner = $this->verifiedUser();
        $data = ['user_token' => 'xoxp-'.bin2hex(random_bytes(12)), 'signing_secret' => bin2hex(random_bytes(16))];
        $this->postJson('/api/slack/account', $data)->assertUnauthorized();
        $this->actingAs($owner)->postJson('/api/slack/account', $data)->assertOk();
        $owner->refresh();
        $state = $this->getJson('/api/bridge')->assertOk()->assertJsonPath('slack_account.workspace', 'Demo workspace');
        foreach ($data as $value) {
            $this->assertStringNotContainsString($value, $owner->getRawOriginal('slack_account'));
            $this->assertStringNotContainsString($value, $state->getContent());
            $this->assertStringNotContainsString($value, $this->getJson('/api/settings/export')->getContent());
        }
        $this->assertDatabaseCount('telegram_accounts', 0);
        $id = $this->postJson('/api/telegram/bots', ['platform' => 'slack', 'username' => 'HelperBot'])->assertCreated()->json('bot.id');
        $this->postJson("/api/telegram/bots/{$id}/test")->assertOk();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/chat.postMessage') && $r->hasHeader('Authorization', 'Bearer '.$data['user_token']));
        $send = function ($team, $channel) use ($data) {
            $payload = ['type' => 'event_callback', 'event_id' => uniqid(), 'team_id' => $team, 'event' => $this->slackBotMessage('Hi', ['channel' => $channel])];
            $ts = time();
            $signature = 'v0='.hash_hmac('sha256', "v0:{$ts}:".json_encode($payload), $data['signing_secret']);

            return $this->postSlackEvent([], signature: $signature, timestamp: $ts, payload: $payload);
        };
        $send('TOTHER', 'DU0TESTBOTS')->assertForbidden();
        $send('T0TEAM', 'DFOREIGN')->assertOk();
        $this->assertNull(TelegramBot::find($id)->test_passed_at);
        $send('T0TEAM', 'DU0TESTBOTS')->assertOk();
        $this->postJson('/api/bridge/activate', ['telegram_bot_id' => $id, 'consent' => true])->assertOk();
        $this->deleteJson('/api/slack/account')->assertOk();
        $this->assertNull($owner->refresh()->slack_account);
        $this->assertNull($owner->liveConnection);
        $send('T0TEAM', 'DU0TESTBOTS')->assertUnauthorized();
    }

    public function test_rejected_slack_token_is_not_persisted(): void
    {
        config(['bridge.slack.user_token' => null]);
        $this->providerOverrides['slack'] = fn () => Http::response(['ok' => false, 'error' => 'invalid_auth']);
        $owner = $this->verifiedUser();
        $data = ['user_token' => 'xoxp-'.bin2hex(random_bytes(12)), 'signing_secret' => bin2hex(random_bytes(16))];
        $this->actingAs($owner)->postJson('/api/slack/account', $data)->assertUnprocessable();
        $this->assertNull($owner->refresh()->slack_account);
    }

    public function test_slack_ids_map_to_integers_and_back(): void
    {
        foreach (['U0TESTBOTS', 'U07ABCDE12', 'W0123456789', 'USLACKBOT'] as $id) {
            $this->assertSame($id, SlackIds::intToMember(SlackIds::memberToInt($id)));
        }
        $this->assertSame('1765000000.000123', SlackIds::intToTs(SlackIds::tsToInt('1765000000.000123')));
        $this->assertSame(1765000000000123, SlackIds::tsToInt('1765000000.000123'));
    }

    public function test_a_slack_bot_is_linked_by_name_or_member_id_but_people_are_rejected(): void
    {
        $user = $this->verifiedUser();
        $this->actingAs($user)->postJson('/api/telegram/bots', ['username' => 'HelperBot'])->assertCreated();

        $bot = TelegramBot::query()->where('user_id', $user->id)->latest('id')->first();
        $this->assertSame([BotStatus::Verified, $this->helperbot, 'slack', 'helperbot'], [$bot->status, $bot->telegram_id, $bot->verification_method, $bot->username]);
        $this->assertSame([], $this->slackCalls('chat.postMessage')); // nothing is sent just to link it
        $this->assertSame(['slack'], $this->getJson('/api/bridge')->json('destinations'));
        $this->assertSame('slack', $bot->platform);

        $this->postJson('/api/telegram/bots', ['username' => 'U0TESTBOTS'])->assertCreated();
        $this->postJson('/api/telegram/bots', ['username' => 'alicemo772001'])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->postJson('/api/telegram/bots', ['username' => 'nobody-here'])->assertStatus(422)->assertJsonValidationErrors('username');
    }

    public function test_full_onboarding_test_and_activation_in_slack_mode(): void
    {
        config(['bridge.slack.pinned_thread_channel_id' => 'DU0TESTBOTS', 'bridge.slack.pinned_thread_ts' => '1765000000.000001']);
        $user = $this->verifiedUser();
        $this->actingAs($user);
        $botId = $this->postJson('/api/telegram/bots', ['username' => 'HelperBot'])->assertCreated()->json('bot.id');

        $this->postJson("/api/telegram/bots/{$botId}/test")->assertOk();
        $this->assertSame(['DU0TESTBOTS', '<@U0TESTBOTS> Hi'], [$this->slackCalls('chat.postMessage')[0]['channel'], $this->slackCalls('chat.postMessage')[0]['text']]);

        $this->assertSame('1765000000.000001', $this->slackCalls('chat.postMessage')[0]['thread_ts']);
        $this->postSlackEvent($this->slackBotMessage('Hello! How can I help?'))->assertOk();
        $this->assertNotNull(TelegramBot::query()->find($botId)->test_passed_at);
        $this->assertSame([], $this->whatsappSends()); // the test reply is not forwarded to WhatsApp

        $this->postJson('/api/bridge/activate', ['telegram_bot_id' => $botId, 'consent' => true])->assertSuccessful();
        $this->assertSame('done', $this->getJson('/api/bridge')->json('step'));
    }

    public function test_round_trip_whatsapp_to_slack_agent_and_back(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $this->postWhatsApp([$this->waMessage('201000000001', 'is 2 < 3 & *why*?', 'wamid.Q1')])->assertOk();

        $post = $this->slackCalls('chat.postMessage')[0];
        $this->assertSame(['DU0TESTBOTS', '<@U0TESTBOTS> is 2 &lt; 3 &amp; *why*?'], [$post['channel'], $post['text']]);
        $this->assertArrayNotHasKey('thread_ts', $post);

        $this->postSlackEvent($this->slackBotMessage('Yes *because* see <https://example.com|the docs> &amp; ask <@U0HUMAN01>'))->assertOk();
        $wa = $this->whatsappSends()[0];
        $this->assertSame(['201000000001', 'Yes *because* see the docs (https://example.com) & ask @alicemo772001'], [$wa['to'], $wa['text']['body']]);
    }

    public function test_only_the_destination_mention_is_active_and_it_is_not_repeated(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $this->postWhatsApp([$this->waMessage('201000000001', '<@U0TESTBOTS> Hi <@U0OTHER>')])->assertOk();

        $this->assertSame('<@U0TESTBOTS> Hi &lt;@U0OTHER&gt;', $this->slackCalls('chat.postMessage')[0]['text']);
    }

    public function test_manual_mention_selects_a_persistent_chat_and_bot_replies_cannot_move_it(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $manual = ['type' => 'message', 'channel' => 'DU0TESTBOTS', 'channel_type' => 'im', 'user' => self::SLACK_SELF,
            'text' => '<@U0TESTBOTS> hello', 'ts' => $this->nextSlackTs(), 'thread_ts' => '1765000000.000005'];
        $this->postSlackEvent($manual)->assertOk();
        $this->postWhatsApp([$this->waMessage('201000000001', 'one')])->assertOk();
        $this->postSlackEvent($this->slackBotMessage('reply', ['thread_ts' => '1765000000.000008']))->assertOk();
        $this->postSlackEvent(array_merge($manual, ['app_id' => 'A123', 'ts' => $this->nextSlackTs(), 'thread_ts' => '1765000000.000009']))->assertOk();
        cache()->forget('system_settings');
        $this->postWhatsApp([$this->waMessage('201000000001', 'two')])->assertOk();

        $posts = $this->slackCalls('chat.postMessage');
        $this->assertSame(['1765000000.000005', '1765000000.000005'], array_column($posts, 'thread_ts'));
        $this->assertSame(['<@U0TESTBOTS> one', '<@U0TESTBOTS> two'], array_column($posts, 'text'));
    }

    public function test_follow_ups_stay_in_the_dm_after_a_threaded_agent_reply(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $this->postWhatsApp([$this->waMessage('201000000001', 'first')])->assertOk();
        $parent = '1765000000.000001';

        $this->postSlackEvent($this->slackBotMessage('answer in a thread', ['thread_ts' => $parent]))->assertOk();
        $this->postWhatsApp([$this->waMessage('201000000001', 'follow-up')])->assertOk();

        $this->assertSame('answer in a thread', $this->whatsappSends()[0]['text']['body']);
        $post = $this->slackCalls('chat.postMessage')[1];
        $this->assertSame(['DU0TESTBOTS', '<@U0TESTBOTS> follow-up'], [$post['channel'], $post['text']]);
        $this->assertArrayNotHasKey('thread_ts', $post);
    }

    public function test_own_messages_people_and_other_channels_are_never_forwarded(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $this->postSlackEvent(['type' => 'message', 'channel' => 'DU0TESTBOTS', 'channel_type' => 'im', 'user' => self::SLACK_SELF, 'text' => 'echo of our own message', 'ts' => $this->nextSlackTs()])->assertOk();
        $this->postSlackEvent(['type' => 'message', 'channel' => 'DU0HUMAN01', 'channel_type' => 'im', 'user' => 'U0HUMAN01', 'text' => 'hi from a person', 'ts' => $this->nextSlackTs()])->assertOk();
        $this->postSlackEvent($this->slackBotMessage('in a channel', ['channel' => 'C0GENERAL', 'channel_type' => 'channel']))->assertOk();
        $this->postSlackEvent($this->slackBotMessage('', ['subtype' => 'message_deleted']))->assertOk();

        $this->assertSame([], $this->whatsappSends());
    }

    public function test_bot_messages_without_a_user_field_are_resolved_through_bots_info(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $event = $this->slackBotMessage('legacy bot message', ['subtype' => 'bot_message']);
        unset($event['user']);
        $this->postSlackEvent($event)->assertOk();

        $this->assertSame('legacy bot message', $this->whatsappSends()[0]['text']['body']);
    }

    public function test_a_streamed_reply_is_forwarded_once_with_its_final_text(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        Bus::fake([FlushSlackMessage::class]);

        $first = $this->slackBotMessage('Thinking…');
        $this->postSlackEvent($first)->assertOk();
        $this->postSlackEvent(['type' => 'message', 'subtype' => 'message_changed', 'channel' => 'DU0TESTBOTS', 'channel_type' => 'im',
            'message' => array_merge($first, ['text' => 'The final answer.']), 'ts' => $this->nextSlackTs()])->assertOk();

        $jobs = Bus::dispatched(FlushSlackMessage::class);
        $this->assertCount(2, $jobs);
        $jobs->each(fn (FlushSlackMessage $job) => $job->handle(app(MessageRouter::class)));

        $sends = $this->whatsappSends();
        $this->assertCount(1, $sends);
        $this->assertSame('The final answer.', $sends[0]['text']['body']);

        // An edit after the reply was forwarded can't change WhatsApp: it is ignored.
        $this->postSlackEvent(['type' => 'message', 'subtype' => 'message_changed', 'channel' => 'DU0TESTBOTS', 'channel_type' => 'im',
            'message' => array_merge($first, ['text' => 'edited later']), 'ts' => $this->nextSlackTs()])->assertOk();
        $this->assertCount(2, Bus::dispatched(FlushSlackMessage::class));
    }

    public function test_an_edit_processed_before_its_original_still_wins(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        Bus::fake([FlushSlackMessage::class]);

        $first = $this->slackBotMessage('Thinking…');
        $edited = array_merge($first, ['text' => 'The final answer.', 'edited' => ['user' => 'U0TESTBOTS', 'ts' => $this->nextSlackTs()]]);
        $this->postSlackEvent(['type' => 'message', 'subtype' => 'message_changed', 'channel' => 'DU0TESTBOTS', 'channel_type' => 'im',
            'message' => $edited, 'previous_message' => $first, 'ts' => $this->nextSlackTs()])->assertOk();
        $this->postSlackEvent($first)->assertOk(); // the original arrives late

        $this->assertCount(1, Bus::dispatched(FlushSlackMessage::class)); // the late original was not stashed
        Bus::dispatched(FlushSlackMessage::class)->each(fn (FlushSlackMessage $job) => $job->handle(app(MessageRouter::class)));
        $this->assertSame(['The final answer.'], array_map(fn ($m) => $m['text']['body'], $this->whatsappSends()));
    }

    public function test_edits_that_do_not_change_content_or_touch_old_messages_are_ignored(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        Bus::fake([FlushSlackMessage::class]);

        $msg = $this->slackBotMessage('same text');
        $this->postSlackEvent(['type' => 'message', 'subtype' => 'message_changed', 'channel' => 'DU0TESTBOTS', 'channel_type' => 'im',
            'message' => $msg + ['reply_count' => 1], 'previous_message' => $msg, 'ts' => $this->nextSlackTs()])->assertOk();
        $old = array_merge($msg, ['ts' => sprintf('%d.000001', now()->subHour()->timestamp), 'text' => 'edited an hour later']);
        $this->postSlackEvent(['type' => 'message', 'subtype' => 'message_changed', 'channel' => 'DU0TESTBOTS', 'channel_type' => 'im',
            'message' => $old, 'ts' => $this->nextSlackTs()])->assertOk();

        $this->assertCount(0, Bus::dispatched(FlushSlackMessage::class));
    }

    public function test_an_empty_streaming_placeholder_is_not_forwarded(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $this->postSlackEvent($this->slackBotMessage(''))->assertOk();
        $this->assertSame([], $this->whatsappSends());
    }

    public function test_block_kit_only_replies_use_the_block_text(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $this->postSlackEvent($this->slackBotMessage('', ['blocks' => [
            ['type' => 'rich_text', 'elements' => [['type' => 'rich_text_section', 'elements' => [
                ['type' => 'text', 'text' => 'Bold', 'style' => ['bold' => true]], ['type' => 'text', 'text' => ' and plain'],
            ]]]],
        ]]))->assertOk();

        $this->assertSame('*Bold* and plain', $this->whatsappSends()[0]['text']['body']);
    }

    public function test_an_ogg_vorbis_voice_from_slack_is_converted_to_an_opus_voice_note(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        Process::fake(function ($process) {
            $cmd = $process->command;
            file_put_contents(end($cmd), "OggS\0\2OpusHead\1converted"); // what ffmpeg writes

            return Process::result();
        });
        $this->postSlackEvent($this->slackBotMessage('Voice test', ['subtype' => 'file_share', 'files' => [
            ['id' => 'F0VOICE1', 'name' => 'reply.ogg', 'mimetype' => 'audio/ogg', 'size' => 14],
        ]]))->assertOk();

        Process::assertRan(fn ($process) => in_array('libopus', $process->command, true));
        $sends = $this->whatsappSends();
        $this->assertSame('audio', $sends[0]['type']);
        $this->assertSame('Voice test', $sends[1]['text']['body']); // a voice note can't carry a caption
        $upload = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn ($r) => str_ends_with($r->url(), '/media'));
        $this->assertStringContainsString('OpusHead', $upload->body());
    }

    public function test_audio_that_cannot_be_converted_still_arrives_as_a_file(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        Process::fake(fn () => Process::result(errorOutput: 'ffmpeg: not found', exitCode: 127));
        $this->postSlackEvent($this->slackBotMessage('Voice test', ['subtype' => 'file_share', 'files' => [
            ['id' => 'F0VOICE1', 'name' => 'reply.ogg', 'mimetype' => 'audio/ogg', 'size' => 14],
        ]]))->assertOk();

        $sends = $this->whatsappSends();
        $this->assertCount(1, $sends);
        $this->assertSame(['document', 'Voice test', 'reply.ogg'], [$sends[0]['type'], $sends[0]['document']['caption'], $sends[0]['document']['filename']]);
    }

    public function test_an_ogg_opus_voice_note_from_slack_reaches_whatsapp_as_audio(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $this->providerOverrides['slack'] = fn ($r) => str_contains($r->url(), 'files.slack.test/download')
            ? Http::response("OggS\0\2OpusHead\1", 200, ['Content-Type' => 'audio/ogg']) : null;
        $this->postSlackEvent($this->slackBotMessage('', ['subtype' => 'file_share', 'files' => [
            ['id' => 'F0VOICE2', 'name' => 'voice.ogg', 'mimetype' => 'audio/ogg', 'size' => 18],
        ]]))->assertOk();

        $this->assertSame('audio', $this->whatsappSends()[0]['type']);
    }

    public function test_media_from_whatsapp_is_uploaded_to_the_slack_dm(): void
    {
        config(['bridge.slack.pinned_thread_channel_id' => 'DU0TESTBOTS', 'bridge.slack.pinned_thread_ts' => '1765000000.000001']);
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $this->postWhatsApp([$this->waMessage('201000000001', '', null, ['type' => 'image', 'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'caption' => 'look']])])->assertOk();

        $this->assertNotEmpty($this->slackCalls('files.getUploadURLExternal'));
        $done = $this->slackCalls('files.completeUploadExternal')[0];
        $this->assertSame('1765000000.000001', $done['thread_ts']);
        $this->assertSame(['DU0TESTBOTS', '<@U0TESTBOTS> look', 'F0UPLOAD1'], [$done['channel_id'], $done['initial_comment'], json_decode($done['files'], true)[0]['id']]);
    }

    public function test_a_client_session_posts_like_the_slack_app_and_lookups_keep_the_user_token(): void
    {
        config(['bridge.slack.client_token' => 'xoxc-client-token', 'bridge.slack.client_cookie' => 'd=xoxd-a%2Fb%2Bc%3D; dbd=v1-signed-abc']);
        $this->app->forgetInstance(\App\Bridge\Providers\SlackUserGateway::class);
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $this->postWhatsApp([$this->waMessage('201000000001', 'hi', 'wamid.C1')])->assertOk();
        $this->postWhatsApp([$this->waMessage('201000000001', '', null, ['type' => 'image', 'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'caption' => 'look']])])->assertOk();

        $requests = collect(Http::recorded())->map(fn ($pair) => $pair[0]);
        $posts = $requests->filter(fn ($r) => preg_match('#/api/(chat\.postMessage|files\.(getUploadURLExternal|completeUploadExternal))$#', $r->url()));
        $this->assertCount(3, $posts);
        foreach ($posts as $r) {
            $this->assertSame('xoxc-client-token', $r->data()['token']);
            $this->assertSame(['d=xoxd-a%2Fb%2Bc%3D; dbd=v1-signed-abc'], $r->header('Cookie')); // full cookie header, verbatim
            $this->assertSame([], $r->header('Authorization'));
            $this->assertSame(['https://app.slack.com'], $r->header('Origin'));
            $this->assertTrue($r->isForm());
        }
        $post = $this->slackCalls('chat.postMessage')[0];
        $this->assertSame(['DU0TESTBOTS', '<@U0TESTBOTS> hi', 'false'], [$post['channel'], $post['text'], $post['unfurl_links']]);

        $open = $requests->first(fn ($r) => str_contains($r->url(), 'conversations.open'));
        $this->assertSame(['Bearer xoxp-test-token'], $open->header('Authorization'));
        $this->assertSame([], $open->header('Cookie'));
    }

    public function test_owner_saves_replaces_and_removes_a_client_session_from_the_dashboard(): void
    {
        config(['bridge.slack.user_token' => null, 'bridge.slack.signing_secret' => null]);
        $owner = $this->verifiedUser();
        $client = ['client_token' => 'xoxc-'.bin2hex(random_bytes(12)), 'client_cookie' => 'd=xoxd-'.bin2hex(random_bytes(8))];
        $this->actingAs($owner)->putJson('/api/slack/client', ['client_cookie' => 'd=xoxd-x; dbd=v1-y'] + $client)->assertNotFound(); // Slack not linked yet
        $this->postJson('/api/slack/account', ['user_token' => 'xoxp-'.bin2hex(random_bytes(12)), 'signing_secret' => bin2hex(random_bytes(16))])->assertOk();
        $owner->refresh(); // the test reuses this model as the request user
        $this->getJson('/api/bridge')->assertJsonPath('slack_account.client_session', false);

        $this->putJson('/api/slack/client', $client)->assertUnprocessable()->assertJsonValidationErrors('client_cookie'); // "d" alone is refused
        $this->putJson('/api/slack/client', ['client_token' => 'xoxp-nope'] + $client)->assertUnprocessable()->assertJsonValidationErrors('client_token');

        $dbd = 'v1-signed-'.bin2hex(random_bytes(8));
        $this->putJson('/api/slack/client', ['client_token' => $client['client_token'], 'client_cookie' => "Cookie: b=1; {$client['client_cookie']}; x=2; dbd={$dbd}"])->assertOk();
        $account = $owner->refresh()->slack_account;
        $this->assertSame([$client['client_token'], "{$client['client_cookie']}; dbd={$dbd}"], [$account['client_token'], $account['client_cookie']]);
        $state = $this->getJson('/api/bridge')->assertJsonPath('slack_account.client_session', true);
        foreach ([$client['client_token'], $dbd] as $secret) {
            $this->assertStringNotContainsString($secret, $owner->getRawOriginal('slack_account'));
            $this->assertStringNotContainsString($secret, $state->getContent());
            $this->assertStringNotContainsString($secret, $this->getJson('/api/settings/export')->getContent());
        }

        $id = $this->postJson('/api/telegram/bots', ['platform' => 'slack', 'username' => 'HelperBot'])->assertCreated()->json('bot.id');
        $this->postJson("/api/telegram/bots/{$id}/test")->assertOk();
        $post = collect(Http::recorded())->map(fn ($pair) => $pair[0])->last(fn ($r) => str_ends_with($r->url(), '/chat.postMessage'));
        $this->assertSame([$client['client_token'], ["{$client['client_cookie']}; dbd={$dbd}"]], [$post->data()['token'], $post->header('Cookie')]);

        // A session of another member is refused and the saved one is kept.
        $this->providerOverrides['slack'] = fn ($r) => str_ends_with($r->url(), '/auth.test') && ($r->data()['token'] ?? '') === 'xoxc-other'
            ? Http::response(['ok' => true, 'user_id' => 'U0SOMEONE', 'team_id' => 'T0TEAM']) : null;
        $this->putJson('/api/slack/client', ['client_token' => 'xoxc-other', 'client_cookie' => "d=xoxd-o; dbd={$dbd}"])->assertUnprocessable()->assertJsonValidationErrors('client_token');
        $this->assertSame($client['client_token'], $owner->refresh()->slack_account['client_token']);

        $this->deleteJson('/api/slack/client')->assertOk();
        $this->assertArrayNotHasKey('client_token', $owner->refresh()->slack_account);
        $this->getJson('/api/bridge')->assertJsonPath('slack_account.client_session', false)->assertJsonPath('slack_account.workspace', 'Demo workspace');
    }

    public function test_a_pin_for_another_dm_is_not_used_for_captionless_uploads(): void
    {
        config(['bridge.slack.pinned_thread_channel_id' => 'DOTHER', 'bridge.slack.pinned_thread_ts' => '1765000000.000001']);
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $this->postWhatsApp([$this->waMessage('201000000001', '', null, ['type' => 'image', 'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg']])])->assertOk();

        $done = $this->slackCalls('files.completeUploadExternal')[0];
        $this->assertSame('<@U0TESTBOTS>', $done['initial_comment']);
        $this->assertArrayNotHasKey('thread_ts', $done);
    }

    public function test_webhook_signature_replay_and_driver_are_enforced(): void
    {
        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $this->postSlackEvent($this->slackBotMessage('x'), signature: 'v0=bad')->assertStatus(401);
        $this->postSlackEvent($this->slackBotMessage('x'), timestamp: time() - 600)->assertStatus(401);
        config(['bridge.destinations' => ['telegram']]); // Slack not offered on this bridge
        $this->postSlackEvent($this->slackBotMessage('x'))->assertStatus(401);
        $this->assertSame([], $this->whatsappSends());
    }

    public function test_url_verification_and_duplicate_deliveries(): void
    {
        $this->postSlackEvent([], payload: ['type' => 'url_verification', 'challenge' => 'abc123'])->assertOk()->assertJson(['challenge' => 'abc123']);

        $this->bridgedUser('Alice', '201000000001', $this->helperbot, 'helperbot');
        $event = $this->slackBotMessage('only once');
        $this->postSlackEvent($event, 'Ev0SAME')->assertOk();
        $this->postSlackEvent($event, 'Ev0SAME')->assertOk(); // Slack retry
        $this->assertCount(1, $this->whatsappSends());
    }
}
