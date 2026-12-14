import http from 'node:http';
import { timingSafeEqual } from 'node:crypto';
import { existsSync } from 'node:fs';
import { chromium } from 'playwright-core';
import { chatUrl, compose, valid } from './sender.mjs';

const secret = process.env.SLACK_WEB_SECRET;
if (!secret || secret.length < 32) throw Error('Set SLACK_WEB_SECRET to a random secret of 32+ characters');
delete process.env.SLACK_WEB_SECRET;
const auth = Buffer.from('Bearer ' + secret);
const context = await chromium.launchPersistentContext('/profile', {
  executablePath: process.env.CHROME_PATH,
  headless: false,
  viewport: null,
  args: [
    '--window-size=1350,820',
    '--window-position=0,0',
    '--disable-notifications',
    '--disable-save-password-bubble',
  ],
  acceptDownloads: false,
  locale: 'en-US',
});
await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: 'https://app.slack.com' });
const page = context.pages()[0] ?? (await context.newPage());
page.setDefaultTimeout(5000);
context.on('close', () => process.exit(1));
process.on('SIGTERM', () => context.close());
const start = process.env.SLACK_WEB_WORKSPACE;
const home =
  start && /^[a-z0-9-]+$/.test(start) ? 'https://' + start + '.slack.com/' : 'https://slack.com/signin';
await page.goto(home, { waitUntil: 'domcontentloaded', timeout: 25000 }).catch(() => {});

let busy = false;
const server = http.createServer(async (req, res) => {
  const reply = (code, data) =>
    res.writeHead(code, { 'content-type': 'application/json' }).end(JSON.stringify(data));
  if (req.method === 'GET' && req.url === '/health') return reply(200, { running: true });
  const token = Buffer.from(req.headers.authorization ?? '');
  if (token.length !== auth.length || !timingSafeEqual(token, auth))
    return reply(403, { error: 'unauthorized' });
  if (req.method !== 'POST' || req.url !== '/send') return reply(404, { error: 'unknown_route' });
  if (busy || existsSync('/tmp/slack-login')) return reply(409, { error: 'busy' });
  busy = true;
  const controller = new AbortController();
  res.on('close', () => controller.abort());
  const timer = setTimeout(() => controller.abort(), 52000);
  try {
    let size = 0;
    const chunks = [];
    for await (const chunk of req) {
      size += chunk.length;
      if (size > 36 * 1024 * 1024) return reply(413, { error: 'too_large' });
      chunks.push(chunk);
    }
    const p = JSON.parse(Buffer.concat(chunks).toString());
    if (!valid(p)) return reply(422, { error: 'invalid_target' });
    const url = chatUrl(p);
    await page.bringToFront();
    if (
      page.url() !== url &&
      !(await page
        .locator('[id^="' + p.channel + '-' + p.thread + '-thread-list-"][id$="_input"]')
        .isVisible())
    )
      await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 18000 });
    const ts = await compose(page, p, controller.signal);
    reply(200, { ts });
  } catch (e) {
    const known = ['draft_present', 'broadcast_enabled', 'draft_mismatch', 'wrong_chat', 'ambiguous_mention'];
    const reason = known.includes(e.message)
      ? e.message
      : page.url().startsWith('https://app.slack.com/client/')
        ? 'not_confirmed'
        : 'login_required';
    console.warn('Slack Web send failed:', reason);
    reply(502, { error: reason });
  } finally {
    clearTimeout(timer);
    busy = false;
  }
});
server.requestTimeout = 20000;
server.listen(3190, '0.0.0.0');
