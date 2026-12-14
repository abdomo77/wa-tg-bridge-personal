// WhatsApp Web (Baileys) sidecar for Personal Bridge.
// - Keeps ONE linked-device session (scan the QR once from the Settings page).
// - Pushes inbound messages / receipts to Laravel in the Meta Cloud API webhook shape, HMAC signed.
// - Exposes a small authenticated HTTP API that Laravel's BaileysWhatsAppGateway calls to send.
// NOTE: this is an unofficial WhatsApp Web client. It is against WhatsApp's Terms of Service and the
// number may be banned. Use a dedicated number, never a personal one.
import http from 'node:http'
import crypto from 'node:crypto'
import fs from 'node:fs'
import fsp from 'node:fs/promises'
import path from 'node:path'
import pino from 'pino'
import makeWASocket, {
  Browsers, DisconnectReason, downloadMediaMessage, fetchLatestBaileysVersion, getContentType,
  isJidBroadcast, isJidGroup, isJidNewsletter, isLidUser, isPnUser, jidDecode, normalizeMessageContent,
  useMultiFileAuthState,
} from 'baileys'
import { MEDIA_TYPES, mapStatus, toCloudMessage, webhook } from './map.js'
import { createTelegramPool, retireLegacySession } from './telegram.js'
import { isOggOpus, oggOpusDuration, WA_VOICE_MIME } from './audio.js'

const env = (k, d) => process.env[k] ?? d
const HOST = env('BAILEYS_HOST', '127.0.0.1')
const PORT = Number(env('BAILEYS_PORT', '3100'))
const SECRET = env('BAILEYS_SECRET', '')
const WEBHOOK_URL = env('BAILEYS_WEBHOOK_URL', 'http://localhost:8000/webhooks/baileys')
const DATA_DIR = path.resolve(env('BAILEYS_DATA_DIR', './data'))
const AUTH_DIR = path.join(DATA_DIR, 'auth')
const MEDIA_DIR = path.join(DATA_DIR, 'media')
const IDS_FILE = path.join(DATA_DIR, 'identities.json')
const MAX_MEDIA = Number(env('BAILEYS_MAX_MEDIA_BYTES', String(100 * 1024 * 1024)))
const MEDIA_TTL_MS = Number(env('BAILEYS_MEDIA_TTL_HOURS', '24')) * 3600_000
const SEND_GAP_MS = Number(env('BAILEYS_SEND_GAP_MS', '1200'))
const PHONE_ID = 'baileys'

if (SECRET.length < 16) {
  console.error('BAILEYS_SECRET must be set (16+ chars) and equal to the value in backend/.env')
  process.exit(1)
}

const log = pino({ level: env('LOG_LEVEL', 'info') })
const quiet = pino({ level: 'silent' })
fs.mkdirSync(MEDIA_DIR, { recursive: true })

// ---------- state ----------
const state = { connection: 'starting', qr: null, me: null, lastError: null, since: Date.now() }
let sock = null
let reconnectDelay = 2000

// Stable identity per LID sender: once a sender is announced to Laravel under an id, keep using it,
// otherwise a verified identity could silently change when a phone mapping appears later.
let ids = { lid: {} }
try { ids = JSON.parse(fs.readFileSync(IDS_FILE, 'utf8')) } catch {}
const saveIds = () => fsp.writeFile(IDS_FILE, JSON.stringify(ids)).catch(() => {})
const lidByOutId = () => Object.fromEntries(Object.entries(ids.lid).map(([lid, out]) => [out, lid]))

// Recent messages, to quote real messages when replying (Baileys needs the full message to quote).
const recent = new Map()
const remember = (msg) => {
  if (!msg?.key?.id) return
  recent.set(msg.key.id, msg)
  if (recent.size > 5000) recent.delete(recent.keys().next().value)
}

// ---------- identity helpers ----------
const user = (jid) => jidDecode(jid)?.user

async function senderId(key) {
  const jid = key.remoteJid
  if (isPnUser(jid)) return user(jid)
  if (!isLidUser(jid)) return null
  const lid = user(jid)
  if (ids.lid[lid]) return ids.lid[lid]
  let pn = isPnUser(key.remoteJidAlt) ? key.remoteJidAlt : null
  if (!pn) pn = await sock.signalRepository.lidMapping.getPNForLID(jid).catch(() => null)
  const out = pn ? user(pn) : lid // fall back to the LID itself; replies are then sent to @lid
  if (!pn) log.warn('sender known only by LID (no phone mapping yet): using the LID as its id')
  ids.lid[lid] = out
  saveIds()
  return out
}

function recipientId(jid) {
  if (isPnUser(jid)) return user(jid)
  if (isLidUser(jid)) return ids.lid[user(jid)] ?? user(jid)
  return null
}

function jidFor(to) {
  const digits = String(to).replace(/\D+/g, '')
  const lid = lidByOutId()[digits]
  // A sender we only know by LID (no phone mapping) must be answered on @lid.
  if (lid && lid === digits) return `${lid}@lid`
  return `${digits}@s.whatsapp.net`
}

// ---------- webhook delivery (signed, with retry) ----------
async function push(payload, attempt = 1, url = WEBHOOK_URL) {
  const body = JSON.stringify(payload)
  const sig = 'sha256=' + crypto.createHmac('sha256', SECRET).update(body).digest('hex')
  try {
    const res = await fetch(url, { method: 'POST', body, headers: { 'Content-Type': 'application/json', 'X-Bridge-Signature': sig }, signal: AbortSignal.timeout(15000) })
    if (!res.ok) throw new Error(`HTTP ${res.status}`)
  } catch (e) {
    if (attempt >= 8) return log.error({ err: e.message }, 'webhook delivery failed permanently')
    const wait = Math.min(60000, 1000 * 2 ** attempt)
    log.warn({ err: e.message, attempt, wait }, 'webhook delivery failed, retrying')
    setTimeout(() => push(payload, attempt + 1, url), wait)
  }
}

// ---------- media store ----------
async function storeMedia(buffer, mime, filename) {
  const id = crypto.randomUUID()
  await fsp.writeFile(path.join(MEDIA_DIR, id), buffer)
  await fsp.writeFile(path.join(MEDIA_DIR, id + '.json'), JSON.stringify({ mime, filename }))
  return id
}
async function readMedia(id) {
  if (!/^[0-9a-f-]{36}$/.test(id)) return null
  try {
    const meta = JSON.parse(await fsp.readFile(path.join(MEDIA_DIR, id + '.json'), 'utf8'))
    return { ...meta, buffer: await fsp.readFile(path.join(MEDIA_DIR, id)) }
  } catch { return null }
}
setInterval(async () => {
  for (const f of await fsp.readdir(MEDIA_DIR).catch(() => [])) {
    const p = path.join(MEDIA_DIR, f)
    const st = await fsp.stat(p).catch(() => null)
    if (st && Date.now() - st.mtimeMs > MEDIA_TTL_MS) await fsp.rm(p, { force: true })
  }
}, 3600_000).unref()

// ---------- inbound ----------
async function onMessage(msg) {
  const key = msg.key
  const jid = key?.remoteJid
  // fromMe: our own sends echo back here; without this filter the bridge would loop.
  if (!jid || key.fromMe || isJidGroup(jid) || isJidBroadcast(jid) || isJidNewsletter(jid)) return
  const content = normalizeMessageContent(msg.message)
  const type = getContentType(content)
  if (!content || !type) return
  const from = await senderId(key)
  if (!from) return

  let mediaId = null
  if (MEDIA_TYPES.has(type)) {
    const m = content[type]
    if (Number(m.fileLength ?? 0) > MAX_MEDIA) {
      log.warn('inbound media too large, forwarding as unsupported')
    } else {
      try {
        const buf = await downloadMediaMessage(msg, 'buffer', {}, { logger: quiet, reuploadRequest: sock.updateMediaMessage })
        mediaId = await storeMedia(buf, m.mimetype ?? 'application/octet-stream', m.fileName ?? null)
      } catch (e) {
        log.warn({ err: e.message }, 'media download failed')
      }
    }
  }
  const cloud = toCloudMessage(content, type, { id: key.id, from, timestamp: msg.messageTimestamp }, mediaId)
  if (!cloud) return
  if (MEDIA_TYPES.has(type) && !mediaId) {
    cloud.type = 'unsupported'
  }
  remember(msg)
  await push(webhook(PHONE_ID, { contacts: [{ wa_id: from, profile: { name: msg.pushName ?? '' } }], messages: [cloud] }))
}

function onUpdates(updates) {
  const statuses = []
  for (const { key, update } of updates) {
    if (!key?.fromMe || update?.status == null) continue
    const status = mapStatus(update.status)
    const recipient = recipientId(key.remoteJid)
    if (!status || !recipient) continue
    statuses.push({ id: key.id, status, recipient_id: recipient, timestamp: String(Math.floor(Date.now() / 1000)) })
  }
  if (statuses.length) push(webhook(PHONE_ID, { statuses }))
}

// ---------- socket lifecycle ----------
async function start() {
  const { state: auth, saveCreds } = await useMultiFileAuthState(AUTH_DIR)
  let version
  try { ({ version } = await fetchLatestBaileysVersion()) } catch {}
  sock = makeWASocket({
    auth, version, logger: quiet, browser: Browsers.macOS('Personal Bridge'),
    markOnlineOnConnect: false, syncFullHistory: false, getMessage: async (k) => recent.get(k.id)?.message,
  })
  sock.ev.on('creds.update', saveCreds)
  sock.ev.on('connection.update', async (u) => {
    if (u.qr) { state.qr = u.qr; state.qrAt = Date.now(); state.connection = 'qr' }
    if (u.connection === 'open') {
      reconnectDelay = 2000
      Object.assign(state, { connection: 'open', qr: null, lastError: null, since: Date.now() })
      state.me = { number: user(sock.user?.id), name: sock.user?.name ?? null }
      log.info({ number: state.me.number }, 'WhatsApp connected')
    }
    if (u.connection === 'close') {
      const code = u.lastDisconnect?.error?.output?.statusCode
      state.lastError = `${code ?? ''} ${u.lastDisconnect?.error?.message ?? ''}`.trim()
      state.me = null
      state.qr = null // never show an expired QR
      if (code === DisconnectReason.loggedOut) {
        log.warn('logged out from the phone; clearing session, a new QR will be generated')
        await fsp.rm(AUTH_DIR, { recursive: true, force: true })
        state.connection = 'logged_out'
        setTimeout(start, 1000)
      } else if (code === DisconnectReason.connectionReplaced) {
        state.connection = 'replaced'
        log.error('session opened somewhere else (another instance with the same auth?). Retrying in 60s')
        setTimeout(start, 60000)
      } else if (code === DisconnectReason.timedOut && !sock?.authState?.creds?.registered) {
        // Nobody scanned the QR in time: get a fresh one right away, forever, without backoff.
        state.connection = 'qr_refresh'
        state.lastError = null
        setTimeout(start, 500)
      } else {
        state.connection = 'reconnecting'
        setTimeout(start, code === DisconnectReason.restartRequired ? 500 : reconnectDelay)
        reconnectDelay = Math.min(reconnectDelay * 2, 60000)
      }
    }
  })
  sock.ev.on('messages.upsert', async ({ messages, type }) => {
    if (type !== 'notify') return
    for (const m of messages) await onMessage(m).catch((e) => log.error({ err: e.message }, 'inbound failed'))
  })
  sock.ev.on('messages.update', onUpdates)
}

// ---------- outbound (paced per recipient) ----------
const lanes = new Map()
function paced(jid, fn) {
  const prev = lanes.get(jid) ?? Promise.resolve()
  const next = prev.catch(() => {}).then(async () => {
    const r = await fn()
    await new Promise((ok) => setTimeout(ok, SEND_GAP_MS + Math.random() * SEND_GAP_MS))
    return r
  })
  lanes.set(jid, next)
  next.finally(() => lanes.get(jid) === next && lanes.delete(jid))
  return next
}

// ---------- "typing…" while the user's bot is working on a reply ----------
// WhatsApp clears the indicator after ~25s, so it is refreshed until a reply is sent or TYPING_MAX_MS passes.
const TYPING_MAX_MS = Number(env('BAILEYS_TYPING_MAX_MS', '60000'))
const TYPING_REFRESH_MS = 10_000
const typing = new Map()
function presence(kind, jid) {
  return sock?.sendPresenceUpdate(kind, jid).catch((e) => log.debug({ err: e.message }, 'presence update failed'))
}
async function startTyping(to) {
  if (state.connection !== 'open') throw httpError(503, 'not_connected', 'WhatsApp session is not connected')
  if (TYPING_MAX_MS <= 0) return { ok: true, typing: false }
  const jid = jidFor(to)
  const prev = typing.get(jid)
  if (prev) clearInterval(prev.timer)
  const until = Date.now() + TYPING_MAX_MS
  // Typing is only shown for an "online" account; the account goes back offline when typing stops,
  // so the linked phone keeps receiving notifications (markOnlineOnConnect is false on purpose).
  await presence('available')
  await presence('composing', jid)
  const timer = setInterval(() => (Date.now() >= until ? stopTyping(jid) : presence('composing', jid)), TYPING_REFRESH_MS)
  typing.set(jid, { timer })
  return { ok: true, typing: true }
}
function stopTyping(jid) {
  const t = typing.get(jid)
  if (!t) return
  clearInterval(t.timer)
  typing.delete(jid)
  presence('paused', jid)
  if (typing.size === 0) presence('unavailable')
}

async function send(body) {
  if (state.connection !== 'open') throw httpError(503, 'not_connected', 'WhatsApp session is not connected')
  const jid = jidFor(body.to)
  stopTyping(jid)
  const quoted = body.replyTo ? recent.get(body.replyTo) : undefined
  let content
  switch (body.type) {
    case 'text': content = { text: String(body.text ?? '') }; break
    case 'location': content = { location: { degreesLatitude: body.location.lat, degreesLongitude: body.location.lng, name: body.location.name, address: body.location.address } }; break
    case 'image': case 'video': case 'audio': case 'document': case 'sticker': {
      const media = await readMedia(String(body.mediaId))
      if (!media) throw httpError(404, 'media_not_found', 'Unknown media id')
      content = { [body.type]: media.buffer, mimetype: media.mime }
      if (body.caption && !['audio', 'sticker'].includes(body.type)) content.caption = body.caption
      if (body.type === 'document') content.fileName = body.filename ?? media.filename ?? 'file'
      if (body.type === 'audio' && isOggOpus(media.buffer)) {
        // Laravel passes the bare MIME ("audio/ogg"); WhatsApp drops a voice note unless it says codecs=opus.
        Object.assign(content, { ptt: true, mimetype: WA_VOICE_MIME, seconds: oggOpusDuration(media.buffer) })
      } else if (body.type === 'audio') {
        content.ptt = false // mp3/m4a/...: sent as a normal audio file, playable as is
      }
      break
    }
    default: throw httpError(400, 'bad_type', 'Unsupported type')
  }
  const sent = await paced(jid, () => sock.sendMessage(jid, content, quoted ? { quoted } : {}))
  remember(sent)
  return { id: sent.key.id }
}

/** Mirrors a reaction on a WhatsApp message; an empty emoji removes it. */
async function react(body) {
  if (state.connection !== 'open') throw httpError(503, 'not_connected', 'WhatsApp session is not connected')
  if (!body.id) throw httpError(400, 'bad_request', 'Missing message id')
  const jid = jidFor(body.to)
  stopTyping(jid) // a reaction can be the bot's whole answer: stop "typing…" like a reply would
  // The key must match the original message exactly; rebuild it only if the message is no longer in memory.
  const key = recent.get(body.id)?.key ?? { remoteJid: jid, id: String(body.id), fromMe: !!body.fromMe }
  await paced(jid, () => sock.sendMessage(key.remoteJid ?? jid, { react: { text: String(body.emoji ?? ''), key } }))
  return { ok: true }
}

// ---------- Telegram user accounts (MTProto), one per bridge user, optional ----------
const TG_WEBHOOK_URL = env('TG_WEBHOOK_URL', WEBHOOK_URL.replace(/\/webhooks\/baileys$/, '/webhooks/telegram-user'))
const tg = createTelegramPool({
  apiId: Number(env('TG_API_ID', '0')), apiHash: env('TG_API_HASH', ''), log, maxAccounts: 1,
  push: (payload) => push(payload, 1, TG_WEBHOOK_URL), storeMedia, readMedia, httpError,
  settleMs: Number(env('TG_SETTLE_MS', '3000')), maxSettleMs: Number(env('TG_MAX_SETTLE_MS', '90000')), sendGapMs: SEND_GAP_MS,
})

// ---------- HTTP API ----------
function httpError(status, code, message) { return Object.assign(new Error(message), { status, code }) }
function authorized(req) {
  const got = Buffer.from(String(req.headers.authorization ?? ''))
  const want = Buffer.from(`Bearer ${SECRET}`)
  return got.length === want.length && crypto.timingSafeEqual(got, want)
}
async function readBody(req, limit) {
  const chunks = []; let size = 0
  for await (const c of req) { size += c.length; if (size > limit) throw httpError(413, 'too_large', 'Body too large'); chunks.push(c) }
  return Buffer.concat(chunks)
}
const json = (res, status, obj) => { res.writeHead(status, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(obj)) }

http.createServer(async (req, res) => {
  try {
    const url = new URL(req.url, 'http://x')
    if (url.pathname === '/health') return json(res, 200, { ok: true })
    if (!authorized(req)) return json(res, 401, { error: { code: 'unauthorized', message: 'Unauthorized' } })

    if (url.pathname.startsWith('/tg/')) {
      const body = req.method === 'POST' ? JSON.parse((await readBody(req, 1 << 20)).toString('utf8') || '{}') : {}
      return json(res, 200, await tg.handle(req.method, url.pathname.slice(3), body))
    }
    if (req.method === 'GET' && url.pathname === '/status') {
      return json(res, 200, { connection: state.connection, qr: state.qr, qr_age_ms: state.qr ? Date.now() - state.qrAt : null, me: state.me, last_error: state.lastError, since: state.since })
    }
    if (req.method === 'POST' && url.pathname === '/logout') {
      await sock?.logout().catch(() => {})
      return json(res, 200, { ok: true })
    }
    if (req.method === 'POST' && url.pathname === '/send') {
      return json(res, 200, await send(JSON.parse((await readBody(req, 1 << 20)).toString('utf8'))))
    }
    if (req.method === 'POST' && url.pathname === '/react') {
      return json(res, 200, await react(JSON.parse((await readBody(req, 1 << 16)).toString('utf8'))))
    }
    if (req.method === 'POST' && url.pathname === '/typing') {
      return json(res, 200, await startTyping(JSON.parse((await readBody(req, 1 << 16)).toString('utf8')).to))
    }
    if (req.method === 'POST' && url.pathname === '/media') {
      const buf = await readBody(req, MAX_MEDIA)
      const filename = req.headers['x-filename'] ? decodeURIComponent(String(req.headers['x-filename'])) : null
      return json(res, 200, { id: await storeMedia(buf, String(req.headers['content-type'] ?? 'application/octet-stream'), filename) })
    }
    const mm = url.pathname.match(/^\/media\/([0-9a-f-]{36})$/)
    if (req.method === 'GET' && mm) {
      const media = await readMedia(mm[1])
      if (!media) return json(res, 404, { error: { code: 'media_not_found', message: 'Unknown media id' } })
      res.writeHead(200, { 'Content-Type': media.mime, 'Content-Length': media.buffer.length, 'X-Filename': encodeURIComponent(media.filename ?? '') })
      return res.end(media.buffer)
    }
    json(res, 404, { error: { code: 'not_found', message: 'Not found' } })
  } catch (e) {
    const status = e.status ?? 502
    if (typeof e.code !== 'string') e.code = undefined // GramJS uses numeric codes; keep ours symbolic
    log.warn({ err: e.message }, 'request failed')
    json(res, status, { error: { code: e.code ?? 'send_failed', message: String(e.errorMessage ?? e.message).slice(0, 300), retry_after: e.retryAfter } })
  }
}).listen(PORT, HOST, () => log.info(`Baileys service on http://${HOST}:${PORT}`))

if (env('BAILEYS_ENABLED', 'true') !== 'false') start().catch((e) => { log.error(e, 'failed to start'); process.exit(1) })
else state.connection = 'disabled'
retireLegacySession(path.join(DATA_DIR, 'telegram.session'), { apiId: Number(env('TG_API_ID', '0')), apiHash: env('TG_API_HASH', ''), log })
  .catch((e) => log.warn({ err: e.message }, 'legacy Telegram session cleanup failed'))
  .then(() => tg.boot())
  .catch((e) => log.error({ err: e.message }, 'telegram account pool failed to start'))
