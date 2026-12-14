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
