<?php

return [

    /*
    |--------------------------------------------------------------------------
    | WhatsApp Cloud API (centralized business number)
    |--------------------------------------------------------------------------
    */
    'whatsapp' => [
        // cloud   = official WhatsApp Cloud API (Meta).
        // baileys = unofficial WhatsApp Web session through baileys-service/ (against WhatsApp ToS; ban risk).
        'driver' => env('WHATSAPP_DRIVER', 'cloud'),
        'baileys_url' => env('BAILEYS_URL', 'http://127.0.0.1:3100'),
        'baileys_secret' => env('BAILEYS_SECRET'),
        'typing_indicator' => (bool) env('BRIDGE_TYPING_INDICATOR', true), // show "typing…" while the user's bot replies (baileys only)
        'graph_url' => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v27.0'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'business_number' => env('WHATSAPP_BUSINESS_NUMBER'), // digits only, used for click-to-chat
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        // Template used to re-open the 24h customer-service window (must be approved in Meta Business Manager).
        'reengage_template' => env('WHATSAPP_REENGAGE_TEMPLATE'),
        'reengage_template_lang' => env('WHATSAPP_REENGAGE_TEMPLATE_LANG', 'en'),
        'service_window_hours' => 24,
        'max_media_bytes' => 16 * 1024 * 1024,
    ],

    /*
    |--------------------------------------------------------------------------
    | Telegram Bot API (centralized bridge bot)
    |--------------------------------------------------------------------------
    */
    'telegram' => [
        // How the Telegram destination is reached (the user picks Telegram or Slack, see 'destinations'):
        // bot     = central Telegram BOT talking to the user's bot through Bot-to-Bot mode (Bot API 10.0+).
        // account = the owner links their OWN Telegram account (MTProto, via baileys-service/) that talks to ANY
        //           bot like a person. "slack" is the legacy value of the old server-wide switch: same as account.
        'driver' => env('TELEGRAM_DRIVER', 'bot'),
        // Safety limit on Telegram accounts kept connected by baileys-service (each one is an open MTProto connection).
        'max_accounts' => 1,
        'account_url' => env('TG_ACCOUNT_URL', env('BAILEYS_URL', 'http://127.0.0.1:3100')),
        'sidecar_secret' => env('BAILEYS_SECRET'),
        'api_url' => env('TELEGRAM_API_URL', 'https://api.telegram.org'),
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_id' => env('TELEGRAM_BOT_ID'), // numeric id of the bridge bot (first part of the token)
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        // "username" (default): address destination bots by @username, as documented for bot-to-bot messaging.
        // "id": address by immutable numeric id (only if verified to work for bot-to-bot on your account).
        // In both modes the response chat.id must equal the verified bot id, otherwise the connection is paused.
        'address_mode' => env('TELEGRAM_ADDRESS_MODE', 'username'),
        'max_upload_bytes' => 50 * 1024 * 1024,
        'max_download_bytes' => 20 * 1024 * 1024,
    ],

    /*
    |--------------------------------------------------------------------------
    | Destinations offered to users
    |--------------------------------------------------------------------------
    | The owner picks where their messages go: "telegram", "slack" or "signal" (Signal: see 'signal' below). Default: slack only when the old
    | server-wide TELEGRAM_DRIVER=slack is set, Telegram otherwise.
    */
    'destinations' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'BRIDGE_DESTINATIONS', env('TELEGRAM_DRIVER') === 'slack' ? 'slack' : 'telegram',
    ))))),

    // One-tap choices shown while picking a bot (comma separated).
    'quick_bots' => [
        'telegram' => array_values(array_filter(array_map('trim', explode(',', (string) env('BRIDGE_QUICK_TELEGRAM_BOTS', ''))))),
        'slack' => array_values(array_filter(array_map('trim', explode(',', (string) env('BRIDGE_QUICK_SLACK_BOTS', ''))))),
        'signal' => array_values(array_filter(array_map('trim', explode(',', (string) env('BRIDGE_QUICK_SIGNAL_BOTS', ''))))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Slack destination
    |--------------------------------------------------------------------------
    | A Slack app installed in ONE workspace. Its user token (xoxp-) acts as a workspace member that writes to
    | the destination bot (e.g. an AI agent) in a DM, like a person. Replies arrive through the Events API at
    | POST /webhooks/slack (user event "message.im"), signed with the app's signing secret.
    */
    'slack' => [
        'api_url' => env('SLACK_API_URL', 'https://slack.com/api'),
        'user_token' => env('SLACK_USER_TOKEN'),
        // Optional Slack client session of the SAME member: the xoxc- token and the "d" + "dbd" cookies of a browser
        // signed in to the workspace (e.g. "d=xoxd-…; dbd=v1-signed-…"). When set, messages are posted with it, so
        // they look typed in the Slack app (no app attribution) and agents that ignore API messages answer them.
        // It expires when that browser signs out. The dashboard stores its own copy; these are the env fallback.
        'client_token' => env('SLACK_CLIENT_TOKEN'),
        'client_cookie' => env('SLACK_CLIENT_COOKIE'),
        'signing_secret' => env('SLACK_SIGNING_SECRET'),
        'user_id' => env('SLACK_USER_ID'), // optional: the bridge member's id; resolved with auth.test when empty
        'pinned_thread_channel_id' => env('SLACK_THREAD_PIN_CHANNEL_ID'),
        'pinned_thread_ts' => env('SLACK_THREAD_PIN_TS'),
        // Agents often post a placeholder and then edit it while they stream. A reply is forwarded only after
        // it stayed unchanged for this many seconds, with its latest text.
        'settle_seconds' => (int) env('SLACK_SETTLE_SECONDS', 4),
        'max_download_bytes' => 100 * 1024 * 1024,
    ],

    /*
    |--------------------------------------------------------------------------
    | Signal destination
    |--------------------------------------------------------------------------
    | The owner links their OWN Signal account as a linked device (QR) of the signal-cli daemon that
    | runtime/start.sh runs inside the bridge container (keys under /state/signal). WhatsApp messages are sent
    | from it to the destination number or username; replies arrive over the daemon's event stream
    | (php artisan bridge:signal-listen). The daemon's HTTP API has NO authentication: it only listens on
    | 127.0.0.1 inside the container, never publish it.
    */
    'signal' => [
        // Off unless signal-cli runs next to the bridge: runtime/start.sh turns it on in the Docker image.
        'enabled' => (bool) env('BRIDGE_SIGNAL_ENABLED', false),
        'url' => env('SIGNAL_CLI_URL', 'http://127.0.0.1:8091'),
        'device_name' => env('SIGNAL_DEVICE_NAME', 'Personal Bridge'),
        // How long the QR code is shown. finishLink keeps waiting up to link_wait_seconds, so a scan in the last
        // seconds still completes. Both below the database queue's retry_after (90 s).
        'link_timeout_seconds' => min(60, max(20, (int) env('SIGNAL_LINK_TIMEOUT', 50))),
        'link_wait_seconds' => 80,
        'max_attachment_bytes' => (int) env('SIGNAL_MAX_ATTACHMENT_MB', 95) * 1024 * 1024,
        // signal-cli stores the attachments of EVERY message the account receives (friends and groups too).
        // bridge:prune deletes them after this many hours; the bridge fetches its destination's within minutes.
        'data_dir' => env('SIGNAL_DATA_DIR', '/state/signal'),
        'attachment_ttl_hours' => (int) env('SIGNAL_ATTACHMENT_TTL_HOURS', 72),
    ],

    /*
    |--------------------------------------------------------------------------
    | Routing / reliability
    |--------------------------------------------------------------------------
    */
    'routing' => [
        'verification_code_ttl_minutes' => 10,
        'bot_challenge_ttl_minutes' => 15,
        'max_verification_attempts' => 5,
        'test_reply_window_seconds' => 120,
        // Loop guard: max bot replies accepted per single inbound WhatsApp message, and per minute per bot.
        'max_replies_per_inbound' => (int) env('BRIDGE_MAX_REPLIES_PER_INBOUND', 25),
        'max_bot_messages_per_minute' => (int) env('BRIDGE_MAX_BOT_MESSAGES_PER_MINUTE', 30),
        'max_user_messages_per_minute' => (int) env('BRIDGE_MAX_USER_MESSAGES_PER_MINUTE', 30),
        'provider_rate_per_second' => [
            'whatsapp' => (int) env('BRIDGE_WHATSAPP_RATE_PER_SECOND', 60),
            'telegram' => (int) env('BRIDGE_TELEGRAM_RATE_PER_SECOND', 25),
        ],
        'circuit_breaker' => [
            'failure_threshold' => 10,
            'window_seconds' => 60,
            'cooldown_seconds' => 30,
        ],
        'held_message_ttl_hours' => 72,
    ],

    'retention' => [
        'webhook_events_days' => 14,
        'temp_media_minutes' => 60,
        'default_content_days' => 7,
    ],

    // Upstream provider cost estimates (micro-units of your billing currency), tracked separately per message.
    'costs' => [
        'whatsapp_outbound_micros' => (int) env('BRIDGE_COST_WA_OUTBOUND_MICROS', 0),
        'whatsapp_template_micros' => (int) env('BRIDGE_COST_WA_TEMPLATE_MICROS', 0),
        'telegram_outbound_micros' => (int) env('BRIDGE_COST_TG_OUTBOUND_MICROS', 0),
    ],

    'media_disk' => env('BRIDGE_MEDIA_DISK', 'local'),
    // Converts audio WhatsApp can't play as a voice note (e.g. Ogg Vorbis) to Ogg Opus. Missing => sent as a file.
    'ffmpeg_path' => env('FFMPEG_PATH', 'ffmpeg'),

];
