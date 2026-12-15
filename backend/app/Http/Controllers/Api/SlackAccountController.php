<?php

namespace App\Http\Controllers\Api;

use App\Bridge\Providers\SlackUserGateway;
use App\Bridge\Services\ConnectionManager;
use App\Bridge\Support\Destinations;
use App\Bridge\Support\ProviderException;
use App\Enums\BotStatus;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SlackAccountController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        abort_unless(Destinations::enabled('slack'), 404);
        abort_if(config('bridge.slack.user_token'), 409);
        $data = $request->validate([
            'user_token' => ['required', 'string', 'max:2048', 'regex:/^xoxp-[a-zA-Z0-9_-]+$/D'],
            'signing_secret' => ['required', 'string', 'regex:/^[a-fA-F0-9]{32}$/D'],
        ]);

        try {
            $me = (new SlackUserGateway($data + config('bridge.slack')))->getWebhookInfo();
        } catch (ProviderException) {
            throw ValidationException::withMessages(['user_token' => __('bridge.slack_unavailable')]);
        }
        if (empty($me['team_id']) || empty($me['user_id']) || ! empty($me['bot_id'])) {
            throw ValidationException::withMessages(['user_token' => __('bridge.slack_unavailable')]);
        }

        DB::transaction(function () use ($request, $data, $me) {
            $owner = $request->user()->newQuery()->lockForUpdate()->findOrFail($request->user()->id);
            abort_if($owner->slack_account, 409);
            $owner->forceFill(['slack_account' => $data + [
                'team_id' => $me['team_id'], 'user_id' => $me['user_id'],
                'workspace' => $me['team'] ?? $me['team_id'], 'member' => $me['user'] ?? $me['user_id'],
            ]])->save();
        });

        return response()->json(['ok' => true]);
    }

    /**
     * Saves (or replaces) the optional Slack client session of the linked member: the xoxc- token and the "d" +
     * "dbd" cookies of a browser signed in to Slack. Messages are then posted like the Slack app does.
     */
    public function storeClient(Request $request): JsonResponse
    {
        abort_unless(Destinations::enabled('slack'), 404);
        $data = $request->validate([
            'client_token' => ['required', 'string', 'max:2048', 'regex:/^xoxc-[a-zA-Z0-9_-]+$/D'],
            'client_cookie' => ['required', 'string', 'max:8192'],
        ]);
        $cookie = self::sessionCookie($data['client_cookie']);
        if ($cookie === null) {
            throw ValidationException::withMessages(['client_cookie' => __('bridge.slack_cookie_invalid')]);
        }
        $account = $request->user()->slack_account;
        abort_unless($account, 404);

        $client = ['client_token' => $data['client_token'], 'client_cookie' => $cookie];
        try {
            $me = (new SlackUserGateway($client + $account + config('bridge.slack')))->clientAuthTest();
        } catch (ProviderException) {
            throw ValidationException::withMessages(['client_token' => __('bridge.slack_client_rejected')]);
        }
        if (($me['user_id'] ?? null) !== $account['user_id'] || ($me['team_id'] ?? null) !== $account['team_id']) {
            throw ValidationException::withMessages(['client_token' => __('bridge.slack_client_other_member')]);
        }

        DB::transaction(function () use ($request, $client) {
            $owner = $request->user()->newQuery()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($owner->slack_account, 404);
            $owner->forceFill(['slack_account' => $client + $owner->slack_account])->save();
        });

        return response()->json(['ok' => true]);
    }

    public function destroyClient(Request $request): JsonResponse
    {
        DB::transaction(function () use ($request) {
            $owner = $request->user()->newQuery()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($owner->slack_account, 404);
            $owner->forceFill(['slack_account' => array_diff_key($owner->slack_account, array_flip(['client_token', 'client_cookie']))])->save();
        });

        return response()->json(['ok' => true]);
    }

    /**
     * Keeps only the "d" and "dbd" cookies from what the user pasted: a whole Cookie header, a "Cookie:" line or a
     * cURL "-b '…'" value. Both are required; Slack answers "d" alone with HTTP 403.
     */
    public static function sessionCookie(string $raw): ?string
    {
        $raw = trim(preg_replace('/^\s*cookie:\s*/i', '', trim($raw, " \t\n\r'\"")));
        $found = [];
        foreach (explode(';', $raw) as $pair) {
            [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            if (in_array($name, ['d', 'dbd'], true) && $value !== '' && preg_match('/^[\x21-\x7E]+$/D', $value)) {
                $found[$name] = $value;
            }
        }

        return isset($found['d'], $found['dbd']) && str_starts_with($found['d'], 'xoxd-')
            ? "d={$found['d']}; dbd={$found['dbd']}"
            : null;
    }

    public function destroy(Request $request, ConnectionManager $connections): JsonResponse
    {
        DB::transaction(function () use ($request, $connections) {
            $owner = $request->user()->newQuery()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($owner->slack_account, 404);
            foreach ($owner->telegramBots()->where('platform', 'slack')->get() as $bot) {
                $connections->disconnectBot($bot, $owner, 'slack_unlinked');
                $bot->update(['status' => BotStatus::Revoked]);
            }
            $owner->forceFill(['slack_account' => null])->save();
        });

        return response()->json(['ok' => true]);
    }
}
