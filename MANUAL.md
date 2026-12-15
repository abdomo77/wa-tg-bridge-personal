# Personal Bridge

Send a WhatsApp message to a dedicated bridge number and get a reply from a Telegram bot in the same chat. One installation has one owner, one dashboard and one active route. English and Arabic are included.

The default setup runs on your computer with SQLite. It uses a local Node service for WhatsApp Web and Telegram, so you can pair both accounts without a public URL. Your computer must stay awake and connected for forwarding to work.

## Before you install

- You need **two different WhatsApp numbers**. Use your everyday number to send messages and a separate number for the bridge. The bridge ignores its own outgoing messages to prevent loops.
- Baileys is an unofficial WhatsApp Web client. Using it can put the linked number at risk of suspension. Use a dedicated number you control.
- You need your own Telegram account, a bot you want to message and your own API ID and hash from [Telegram API development tools](https://my.telegram.org).
- Use macOS or Linux with PHP 8.4 or 8.5, PDO SQLite, mbstring, XML, curl, Composer 2, and Node.js 22.16+ with npm. FFmpeg is optional for audio conversion.

## Install once

From the folder containing this README, run the following commands.

```sh
node setup.mjs
npm --prefix baileys-service ci --ignore-scripts
cd backend
composer install
npm ci
npm run build
php artisan migrate --force
php artisan bridge:owner
```

The first command generates local keys and an empty database. It refuses to overwrite existing settings. The last command prompts for the owner's email and password. There is no registration page or default password.

For Slack only, set `BRIDGE_DESTINATIONS=slack` in `backend/.env` and skip Telegram credentials. For Telegram, edit `baileys-service/.env` in the project root. Fill in `TG_API_ID` and `TG_API_HASH` from Telegram. Keep the generated shared secret unchanged in both settings files.

## Start and pair

Run `npm start` from `backend`. This starts the web app, queue worker, scheduler and Node service. Open [the local dashboard](http://127.0.0.1:8000) and sign in. Stop all four processes with Ctrl+C. To start again, run the same command.

1. In **Settings**, scan the QR code using Linked devices on the dedicated WhatsApp phone.
2. On **Overview**, choose **Finish setup**. Enter your everyday WhatsApp number with its country code. Send the verification message from that number to the bridge number.
3. Link Telegram by QR code or phone, then enter the bot username. Run the connection test and activate forwarding.
4. Message the bridge number from your everyday phone. Check **Message logs** if a reply does not arrive. Run `php artisan bridge:doctor` in another terminal inside `backend` to check the configured services.

## Privacy

Keep the dashboard and Node service on loopback. Anyone with access to a linked session may be able to use the corresponding account. Protect both `.env` files, `baileys-service/data`, `backend/database/database.sqlite` and `backend/storage`. Keep backups private and preserve the original application key. Never share login codes, QR screenshots or diagnostic output containing account details.

The bridge processes messages and attachments locally and forwards them to the selected provider and bot. Message text history is off by default. Delivery metadata, temporary files, queued work and linked sessions can still exist locally. Unlink the devices in WhatsApp and Telegram when retiring an installation.

## Other integrations

The default setup uses Telegram account mode. Optional Slack, Telegram Bot API and WhatsApp Cloud API integrations require additional provider settings and publicly reachable HTTPS webhook endpoints. See `backend/.env.example` for the configuration names. Keep the dashboard and local Node port private. Restart the services after changing settings.

To post to Slack like the Slack app (some agents ignore app-attributed messages), save a client session in **Connections → Slack**, or set `SLACK_CLIENT_TOKEN` (`xoxc-…`) and `SLACK_CLIENT_COOKIE` in `backend/.env`. The cookie needs both `d` and `dbd` and contains a space, so quote it: `SLACK_CLIENT_COOKIE="d=xoxd-…; dbd=v1-signed-…"`. The README explains where to copy them. Run `php artisan bridge:doctor` to check the session.

## Tests

From the repository root after installation, run `npm --prefix baileys-service test`, `npm --prefix backend run build` and `(cd backend && php artisan test)`. Provider tests use simulated responses.
