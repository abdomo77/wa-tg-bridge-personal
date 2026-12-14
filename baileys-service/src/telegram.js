// Telegram USER accounts (MTProto via GramJS), one per bridge user.
// Each user links their OWN Telegram account (QR code or phone + code + 2FA password); the bridge then talks to
// the bot the user picked exactly like that person would: no Bot-to-Bot mode, no token, no cooperation from
// the bot owner. Replies from that bot are pushed to Laravel in the Bot API "Update" shape with the account id.
// Privacy: only private messages from the bots Laravel allowed for an account are forwarded. Messages from
// people, groups, channels and other bots never leave this process.
// Sessions live in Laravel (encrypted); this service keeps them in memory only and asks for them on boot.
import fsp from 'node:fs/promises'
import { Api, TelegramClient } from 'telegram'
import { StringSession } from 'telegram/sessions/index.js'
import { NewMessage, Raw } from 'telegram/events/index.js'
import { EditedMessage } from 'telegram/events/EditedMessage.js'
import { CustomFile } from 'telegram/client/uploads.js'
import { oggOpusDuration } from './audio.js'

const ENTITY_TYPES = {
  MessageEntityBold: 'bold', MessageEntityItalic: 'italic', MessageEntityUnderline: 'underline',
  MessageEntityStrike: 'strikethrough', MessageEntitySpoiler: 'spoiler', MessageEntityCode: 'code',
  MessageEntityPre: 'pre', MessageEntityTextUrl: 'text_link', MessageEntityUrl: 'url', MessageEntityBlockquote: 'blockquote',
}

/** GramJS entities -> Bot API entities (both use UTF-16 offsets). */
export function mapEntities(entities = []) {
  return (entities ?? []).map((e) => {
    const type = ENTITY_TYPES[e.className]
    if (!type) return null
    const out = { type, offset: e.offset, length: e.length }
    if (type === 'text_link') out.url = e.url
    if (type === 'pre' && e.language) out.language = e.language
    return out
  }).filter(Boolean)
}

/** Inline/reply keyboard labels, so options offered by a bot as buttons are not silently lost. */
export function buttonLabels(markup) {
  const rows = markup?.rows ?? []
  return rows.flatMap((r) => (r.buttons ?? []).map((b) => b.text)).filter(Boolean)
}

const EXT_BY_MIME = {
  'audio/ogg': 'ogg', 'audio/opus': 'ogg', 'audio/mpeg': 'mp3', 'audio/mp3': 'mp3', 'audio/mp4': 'm4a', 'audio/x-m4a': 'm4a',
  'audio/aac': 'aac', 'audio/amr': 'amr', 'audio/wav': 'wav', 'audio/x-wav': 'wav', 'audio/webm': 'webm',
  'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp', 'image/gif': 'gif',
  'video/mp4': 'mp4', 'video/3gpp': '3gp', 'video/quicktime': 'mov', 'application/pdf': 'pdf',
}
const EXT_BY_TYPE = { photo: 'jpg', voice: 'ogg', video: 'mp4', audio: 'mp3', sticker: 'webp' }

/**
 * File name to upload under. GramJS derives the MIME type (and whether the file is audio at all) from the
 * extension, so a name without one turns a voice note into a generic, unplayable file.
 */
export function uploadName(filename, mime, type) {
  const base = String(mime ?? '').split(';')[0].trim().toLowerCase()
  const ext = type === 'voice' ? 'ogg' : EXT_BY_MIME[base] ?? EXT_BY_TYPE[type] ?? 'bin'
  const name = String(filename ?? '').split(/[\\/]/).pop()
  if (!name) return `${type === 'voice' ? 'voice' : 'file'}.${ext}`
  if (type === 'voice') return name.replace(/\.[^.]*$/, '') + '.ogg'
  return /\.[a-z0-9]{1,5}$/i.test(name) ? name : `${name}.${ext}`
}


/**
 * Builds a Bot API Message object from plain fields extracted from a GramJS message.
 * @param {object} m  { id, date, text, entities, replyTo, botId, username, firstName, media, buttons }
 *   media = { kind: photo|video|voice|audio|document|sticker|animation|video_note, fileId, mime, fileName, size, animated }
 *         | { kind: 'location', lat, lng } | { kind: 'venue', lat, lng, title, address } | { kind: 'contact', ... } | { kind: 'poll', ... } | { kind: 'dice', ... }
 */
export function toBotApiMessage(m) {
  const msg = {
    message_id: m.id,
    date: m.date,
    from: { id: Number(m.botId), is_bot: true, username: m.username, first_name: m.firstName ?? m.username },
    chat: { id: Number(m.botId), type: 'private', username: m.username },
  }
  if (m.replyTo) msg.reply_to_message = { message_id: m.replyTo }
  let text = m.text ?? ''
  if (m.buttons?.length) text = `${text}${text ? '\n\n' : ''}[${m.buttons.join(' | ')}]`
  const md = m.media
  if (!md) {
    msg.text = text
    msg.entities = mapEntities(m.entities)
    return msg
  }
  if (text) { msg.caption = text; msg.caption_entities = mapEntities(m.entities) }
  const file = { file_id: md.fileId, file_unique_id: md.fileId, file_size: md.size, mime_type: md.mime }
  switch (md.kind) {
    case 'photo': msg.photo = [{ ...file, width: 0, height: 0 }]; break
    case 'document': msg.document = { ...file, file_name: md.fileName }; break
    case 'sticker': msg.sticker = { ...file, is_animated: !!md.animated, is_video: md.mime === 'video/webm' }; break
    case 'video': case 'voice': case 'audio': case 'animation': case 'video_note': msg[md.kind] = file; break
    case 'location': msg.location = { latitude: md.lat, longitude: md.lng }; break
    case 'venue': msg.venue = { location: { latitude: md.lat, longitude: md.lng }, title: md.title, address: md.address }; break
    case 'contact': msg.contact = { first_name: md.firstName, last_name: md.lastName, phone_number: md.phone }; break
    case 'poll': msg.poll = { question: md.question, options: md.options.map((t) => ({ text: t })) }; break
    case 'dice': msg.dice = { emoji: md.emoji, value: md.value }; break
    default: if (!msg.caption) msg.text = text || '[Unsupported Telegram message type]'
  }
  return msg
}

/**
 * The reaction a bot currently has on one of our messages, as a Bot API ReactionType list.
 * We never react ourselves, so any reaction not marked as ours (chosenOrder / my) is the bot's.
 */
export function botReactions(reactions) {
  const recent = (reactions?.recentReactions ?? []).filter((r) => !r.my).map((r) => r.reaction)
  const counted = (reactions?.results ?? []).filter((r) => r.chosenOrder == null && r.count > 0).map((r) => r.reaction)
  return (recent.length ? recent : counted).map((r) => {
    if (r?.className === 'ReactionEmoji') return { type: 'emoji', emoji: r.emoticon }
    if (r?.className === 'ReactionCustomEmoji') return { type: 'custom_emoji', custom_emoji_id: String(r.documentId) }
    return { type: 'paid' }
  }).slice(0, 1)
}

/** Bot API "message_reaction" update for a reaction a bot put on (or removed from) one of our messages. */
export function toReactionUpdate({ meId, botId, username, msgId, date, oldReaction, newReaction }) {
  return {
    update_id: `r${meId}:${msgId}:${date}:${newReaction.map((r) => r.emoji ?? r.type).join(',')}`,
    message_reaction: {
      chat: { id: Number(botId), type: 'private', username },
      message_id: Number(msgId),
      user: { id: Number(botId), is_bot: true, username, first_name: username },
      date,
      old_reaction: oldReaction,
      new_reaction: newReaction,
    },
  }
}

const textOf = (t) => (typeof t === 'string' ? t : t?.text ?? '')
const attr = (doc, cls) => doc?.attributes?.find((a) => a.className === cls)

const REVOKED_ERRORS = new Set(['AUTH_KEY_UNREGISTERED', 'SESSION_REVOKED', 'SESSION_EXPIRED', 'USER_DEACTIVATED', 'USER_DEACTIVATED_BAN', 'AUTH_KEY_DUPLICATED'])
export const isRevokedError = (e) => REVOKED_ERRORS.has(e?.errorMessage)

/** Only private messages from an allowed bot may leave the service. */
export function shouldForward({ isPrivate, senderIsBot, senderId }, allowed) {
  return !!isPrivate && !!senderIsBot && allowed.has(String(senderId))
}

/** tg://login link a Telegram app opens (or scans) to approve a QR login. */
export const qrLoginUrl = (token) => `tg://login?token=${Buffer.from(token).toString('base64url')}`

/**
 * One user's Telegram account.
 * @param {object} o { id, apiId, apiHash, log, push, storeMedia, readMedia, httpError, settleMs, maxSettleMs, sendGapMs, onRevoked, makeClient }
 */
export function createAccount(o) {
  const { id, apiId, apiHash, push, storeMedia, readMedia, httpError, settleMs, maxSettleMs, sendGapMs } = o
  const log = o.log.child ? o.log.child({ account: id }) : o.log
  const st = { connection: 'logged_out', me: null, phone: null, phoneCodeHash: null, hint: null, qrUrl: null, lastError: null }
  let client = null
  let allowed = new Set()
  let qrTimer = null
  let pwWaiter = null // QR login with 2FA: resolves the password the user types next
  let pwAttempt = null // { resolve, reject } for the request that typed it
  const pending = new Map() // msgId -> { timer, firstAt, message, sender }
  const lanes = new Map()
  const entities = new Map() // '@username' / id -> entity, to avoid repeated ResolveUsername calls
  const reacted = new Map() // our msg id -> last reaction list pushed (JSON), so plain edits are not re-sent

  const newClient = async (session = '') => {
    await dropClient()
    client = o.makeClient ? o.makeClient(session) : new TelegramClient(new StringSession(session), apiId, apiHash, { connectionRetries: 10, autoReconnect: true })
    client.setLogLevel?.('error')
    await client.connect()
  }
  async function dropClient() {
    clearTimeout(qrTimer)
    const c = client
    client = null
    try { await c?.disconnect() } catch {}
    try { await c?.destroy?.() } catch {}
  }

  async function resolve(target) {
    const k = String(target).toLowerCase()
    if (entities.has(k)) return entities.get(k)
    const e = await client.getEntity(String(target).startsWith('@') ? String(target) : BigInt(String(target)))
    entities.set(k, e)
    if (e.username) entities.set('@' + e.username.toLowerCase(), e)
    return e
  }

  async function onAuthorized() {
    const me = await client.getMe()
    st.me = { id: String(me.id), username: me.username ?? null, name: [me.firstName, me.lastName].filter(Boolean).join(' ') }
    Object.assign(st, { connection: 'open', phoneCodeHash: null, phone: null, hint: null, qrUrl: null, lastError: null })
    clearTimeout(qrTimer)
    client.addEventHandler((e) => onIncoming(e.message, false), new NewMessage({ incoming: true }))
    client.addEventHandler((e) => onIncoming(e.message, true), new EditedMessage({ incoming: true }))
    // In private chats a reaction on one of OUR messages arrives as an edit of that message (or as updateMessageReactions).
    client.addEventHandler(onReactionUpdate, new Raw({ types: [Api.UpdateEditMessage, Api.UpdateMessageReactions] }))
    pwAttempt?.resolve(); pwAttempt = null
    log.info({ username: st.me.username }, 'Telegram account connected')
  }

  async function revoked(reason) {
    if (st.connection === 'revoked') return
    log.warn({ reason }, 'Telegram session ended outside the bridge')
    Object.assign(st, { connection: 'revoked', lastError: reason })
    await dropClient()
    o.onRevoked?.(id)
    await push({ account_id: id, event: 'revoked', reason })
  }

  // ----- inbound: only private messages FROM ALLOWED BOTS (privacy) -----
  async function onIncoming(message, isEdit) {
    try {
      if (!message?.isPrivate) return
      const sender = await message.getSender()
      if (!shouldForward({ isPrivate: message.isPrivate, senderIsBot: sender?.bot, senderId: sender?.id }, allowed)) return
      const key = String(message.id)
      if (!isEdit) log.info({ bot: sender.username, msg: message.id }, 'bot message received')
      const p = pending.get(key)
      if (!p && isEdit) return // late edit of an already forwarded message: ignore (no duplicate spam)
      // Many assistant bots "stream" by editing a placeholder: wait until the message stops changing.
      const entry = p ?? { firstAt: Date.now() }
      clearTimeout(entry.timer)
      entry.message = message
      entry.sender = sender
      const wait = Math.max(0, Math.min(settleMs, entry.firstAt + maxSettleMs - Date.now()))
      entry.timer = setTimeout(() => flush(key), wait)
      pending.set(key, entry)
    } catch (e) {
      log.warn({ err: e.message }, 'telegram inbound failed')
    }
  }

  async function onReactionUpdate(u) {
    try {
      const isEdit = u.className === 'UpdateEditMessage'
      const m = isEdit ? u.message : null
      if (isEdit && (!m?.out || !m.reactions)) return
      const peer = isEdit ? m.peerId : u.peer
      if (peer?.className !== 'PeerUser' || !allowed.has(String(peer.userId))) return
      const msgId = isEdit ? m.id : u.msgId
      const newReaction = botReactions(isEdit ? m.reactions : u.reactions)
      const k = `${peer.userId}:${msgId}`
      const prev = reacted.get(k)
      const now = JSON.stringify(newReaction)
      if (prev === now || (prev === undefined && !newReaction.length)) return
      const bot = await resolve(String(peer.userId))
      if (!bot?.bot) return
      reacted.set(k, now)
      if (reacted.size > 5000) reacted.delete(reacted.keys().next().value)
      await push({ account_id: id, ...toReactionUpdate({
        meId: st.me?.id, botId: String(bot.id), username: bot.username, msgId,
        date: Math.floor(Date.now() / 1000), oldReaction: prev ? JSON.parse(prev) : [], newReaction,
      }) })
      log.info({ bot: bot.username, msg: msgId, reaction: newReaction[0]?.emoji ?? '(removed)' }, 'bot reaction forwarded to bridge')
    } catch (e) {
      log.warn({ err: e.message }, 'telegram reaction failed')
    }
  }

  async function flush(key) {
    const entry = pending.get(key)
    pending.delete(key)
    if (!entry || !client) return
    const { message, sender } = entry
    try {
      const media = await extractMedia(message)
      const msg = toBotApiMessage({
        id: message.id, date: message.editDate ?? message.date, text: message.message, entities: message.entities,
        replyTo: message.replyToMsgId, botId: String(sender.id), username: sender.username, firstName: sender.firstName,
        media, buttons: buttonLabels(message.replyMarkup),
      })
      await push({ account_id: id, update_id: `u${st.me?.id}:${message.id}`, message: msg })
      log.info({ bot: sender.username, msg: message.id }, 'bot message forwarded to bridge')
    } catch (e) {
      log.warn({ err: e.message }, 'telegram forward to bridge failed')
    }
  }

  async function extractMedia(m) {
    if (!m.media || m.media.className === 'MessageMediaWebPage') return null
    if (m.venue) return { kind: 'venue', lat: m.venue.geo.lat, lng: m.venue.geo.long, title: m.venue.title, address: m.venue.address }
    if (m.geo) return { kind: 'location', lat: m.geo.lat, lng: m.geo.long }
    if (m.contact) return { kind: 'contact', firstName: m.contact.firstName, lastName: m.contact.lastName, phone: m.contact.phoneNumber }
    if (m.poll) return { kind: 'poll', question: textOf(m.poll.poll.question), options: m.poll.poll.answers.map((a) => textOf(a.text)) }
    if (m.dice) return { kind: 'dice', emoji: m.dice.emoticon, value: m.dice.value }
    const doc = m.document
    const kind = m.photo ? 'photo' : m.sticker ? 'sticker' : m.voice ? 'voice' : m.videoNote ? 'video_note' : m.gif ? 'animation'
      : m.video ? 'video' : m.audio ? 'audio' : doc ? 'document' : null
    if (!kind) return { kind: 'unsupported' }
    const buffer = await client.downloadMedia(m)
    if (!buffer) return { kind: 'unsupported' }
    const mime = m.photo ? 'image/jpeg' : doc?.mimeType ?? 'application/octet-stream'
    const fileName = attr(doc, 'DocumentAttributeFilename')?.fileName ?? null
    const fileId = await storeMedia(Buffer.from(buffer), mime, fileName)
    return { kind, fileId, mime, fileName, size: buffer.length, animated: mime === 'application/x-tgsticker' }
  }

  // ----- outbound -----
  function paced(key, fn) {
    const prev = lanes.get(key) ?? Promise.resolve()
    const next = prev.catch(() => {}).then(async () => {
      const r = await fn()
      await new Promise((ok) => setTimeout(ok, sendGapMs))
      return r
    })
    lanes.set(key, next)
    next.finally(() => lanes.get(key) === next && lanes.delete(key))
    return next
  }

  function requireOpen() {
    if (st.connection === 'revoked') throw httpError(403, 'session_revoked', 'The Telegram session was ended; link the account again')
    if (st.connection !== 'open' || !client) throw httpError(503, 'not_connected', 'Telegram account is not logged in')
  }

  async function guard(fn) {
    try {
      return await fn()
    } catch (e) {
      if (isRevokedError(e)) {
        await revoked(e.errorMessage)
        throw httpError(403, 'session_revoked', 'The Telegram session was ended; link the account again')
      }
      throw e
    }
  }

  async function send(b) {
    requireOpen()
    let entity
    try {
      entity = await guard(() => resolve(b.to))
    } catch (e) {
      if (e.status) throw e
      throw httpError(400, 'chat_not_found', 'Bad Request: chat not found')
    }
    if (!entity.bot) throw httpError(403, 'forbidden', 'Destination is not a bot')
    const replyTo = b.replyTo ? Number(b.replyTo) : undefined
    const sent = await paced(String(entity.id), async () => {
      try {
        return await guard(async () => {
          switch (b.type) {
            case 'text':
              return await client.sendMessage(entity, { message: String(b.text ?? ''), replyTo, linkPreview: false })
            case 'location':
              return await client.sendMessage(entity, {
                file: new Api.InputMediaGeoPoint({ geoPoint: new Api.InputGeoPoint({ lat: b.lat, long: b.lng }) }), replyTo,
              })
            default: {
              const media = await readMedia(String(b.mediaId))
              if (!media) throw httpError(404, 'media_not_found', 'Unknown media id')
              const name = uploadName(media.filename, media.mime, b.type)
              // A voice note needs the explicit voice attribute (with its length) to show as a playable recording.
              const attributes = b.type === 'voice'
                ? [new Api.DocumentAttributeAudio({ voice: true, duration: oggOpusDuration(media.buffer) })]
                : undefined
              return await client.sendFile(entity, {
                file: new CustomFile(name, media.buffer.length, '', media.buffer), caption: b.caption ?? '', replyTo, attributes,
                voiceNote: b.type === 'voice', forceDocument: b.type === 'document', supportsStreaming: b.type === 'video',
              })
            }
          }
        })
      } catch (e) {
        if (e.status) throw e
        if (e.seconds) throw Object.assign(httpError(429, 'rate_limited', `Too Many Requests: retry after ${e.seconds}`), { retryAfter: e.seconds })
        throw httpError(400, 'telegram_error', e.errorMessage ?? e.message)
      }
    })
    return { message_id: sent.id, date: sent.date, chat: { id: Number(entity.id), type: 'private', username: entity.username } }
  }

  async function getChat(b) {
    requireOpen()
    try {
      const e = await guard(() => resolve(b.chat))
      return { id: Number(e.id), type: 'private', username: e.username ?? null, first_name: e.firstName ?? null, is_bot: !!e.bot }
    } catch (e) {
      if (e.status) throw e
      throw httpError(400, 'chat_not_found', 'Bad Request: chat not found')
    }
  }

  // ----- sessions handed over by Laravel -----
  async function connect(b) {
    allowed = new Set((b.allowed_bot_ids ?? []).map(String))
    if (st.connection === 'open' && client) return { connection: 'open' }
    if (!b.session) throw httpError(422, 'bad_request', 'Missing session')
    await newClient(String(b.session))
    let ok = false
    try { ok = await client.checkAuthorization() } catch {}
    if (!ok) {
      await revoked('session_invalid')
      return { connection: 'revoked' }
    }
    await onAuthorized()
    return { connection: 'open' }
  }

  /** Periodic check: notices a session the user ended from Telegram → Settings → Devices. */
  async function healthCheck() {
    if (st.connection !== 'open' || !client) return
    try {
      await client.invoke(new Api.updates.GetState())
    } catch (e) {
      if (isRevokedError(e)) await revoked(e.errorMessage)
    }
  }

  // ----- login, driven by the user's dashboard -----
  const loginParams = () => ({
    // QR login with two-step verification: wait for the password the user types next.
    password: async (hint) => {
      Object.assign(st, { connection: 'password_needed', hint: hint ?? null, qrUrl: null })
      return new Promise((ok) => { pwWaiter = ok })
    },
    onError: async (e) => {
      if (pwAttempt) { pwAttempt.reject(e); pwAttempt = null; return false } // wrong password: ask again
      st.lastError = e.errorMessage ?? e.message
      return true
    },
  })

  async function loginQr() {
    if (!(apiId > 0 && apiHash.length >= 16)) throw httpError(400, 'disabled', 'Set TG_API_ID and TG_API_HASH first')
    await newClient('')
    allowed = new Set()
    Object.assign(st, { connection: 'qr', me: null, qrUrl: null, hint: null, lastError: null })
    let first
    const ready = new Promise((ok) => { first = ok })
    const c = client
    c.signInUserWithQrCode({ apiId, apiHash }, {
      qrCode: async ({ token }) => { st.qrUrl = qrLoginUrl(token); first() },
      ...loginParams(),
    }).then(async () => {
      if (client === c) await onAuthorized()
    }).catch((e) => {
      if (client !== c) return
      log.warn({ err: e.errorMessage ?? e.message }, 'QR login failed')
      Object.assign(st, { connection: 'logged_out', qrUrl: null, lastError: e.errorMessage ?? e.message })
      dropClient()
    })
    // A QR login nobody scans is abandoned after a few minutes.
    qrTimer = setTimeout(() => {
      if (client === c && st.connection === 'qr') {
        Object.assign(st, { connection: 'logged_out', qrUrl: null, lastError: 'qr_expired' })
        dropClient()
      }
    }, 5 * 60_000)
    await Promise.race([ready, new Promise((ok) => setTimeout(ok, 15_000))])
    return status()
  }

  async function loginStart(b) {
    if (!(apiId > 0 && apiHash.length >= 16)) throw httpError(400, 'disabled', 'Set TG_API_ID and TG_API_HASH first')
    const phone = String(b.phone ?? '').replace(/[^\d+]/g, '')
    if (phone.length < 8) throw httpError(422, 'bad_phone', 'Invalid phone number')
    await newClient('')
    allowed = new Set()
    let sent
    try {
      sent = await client.sendCode({ apiId, apiHash }, phone)
    } catch (e) {
      if (e.seconds) throw Object.assign(httpError(429, 'rate_limited', `Too Many Requests: retry after ${e.seconds}`), { retryAfter: e.seconds })
      throw httpError(422, /PHONE_NUMBER/.test(e.errorMessage ?? '') ? 'bad_phone' : 'telegram_error', e.errorMessage ?? e.message)
    }
    Object.assign(st, { connection: 'code_sent', me: null, phone, phoneCodeHash: sent.phoneCodeHash, lastError: null, qrUrl: null })
    return { ok: true, via_app: sent.isCodeViaApp, connection: st.connection }
  }

  async function loginCode(b) {
    if (st.connection !== 'code_sent' || !client) throw httpError(409, 'bad_state', 'Request a code first')
    try {
      const res = await client.invoke(new Api.auth.SignIn({ phoneNumber: st.phone, phoneCodeHash: st.phoneCodeHash, phoneCode: String(b.code ?? '').trim() }))
      if (res.className === 'auth.AuthorizationSignUpRequired') throw httpError(422, 'no_account', 'This phone number has no Telegram account')
    } catch (e) {
      if (e.errorMessage === 'SESSION_PASSWORD_NEEDED') {
        const pw = await client.invoke(new Api.account.GetPassword())
        Object.assign(st, { connection: 'password_needed', hint: pw.hint ?? null })
        return { ok: true, password_needed: true, ...status() }
      }
      if (e.status) throw e
      if (e.seconds) throw Object.assign(httpError(429, 'rate_limited', `Too Many Requests: retry after ${e.seconds}`), { retryAfter: e.seconds })
      throw httpError(422, 'bad_code', e.errorMessage ?? e.message)
    }
    await onAuthorized()
    return status()
  }

  async function loginPassword(b) {
    if (st.connection !== 'password_needed' || !client) throw httpError(409, 'bad_state', 'No password requested')
    const password = String(b.password ?? '')
    if (pwWaiter) { // QR login waiting inside GramJS
      const attempt = new Promise((resolve, reject) => { pwAttempt = { resolve, reject } })
      const give = pwWaiter
      pwWaiter = null
      give(password)
      try {
        await attempt
      } catch (e) {
        if (e.seconds) throw Object.assign(httpError(429, 'rate_limited', `Too Many Requests: retry after ${e.seconds}`), { retryAfter: e.seconds })
        throw httpError(422, 'bad_password', e.errorMessage ?? 'Wrong password')
      }
      return status()
    }
    let failure = null
    try {
      await client.signInWithPassword({ apiId, apiHash }, {
        password: async () => password,
        onError: async (e) => { failure = e; return true },
      })
    } catch {
      if (failure?.seconds) throw Object.assign(httpError(429, 'rate_limited', `Too Many Requests: retry after ${failure.seconds}`), { retryAfter: failure.seconds })
      throw httpError(422, 'bad_password', failure?.errorMessage ?? 'Wrong password')
    }
    await onAuthorized()
    return status()
  }

  async function logout() {
    try { await client?.invoke(new Api.auth.LogOut()) } catch {}
    await dropClient()
    Object.assign(st, { connection: 'logged_out', me: null, phoneCodeHash: null, hint: null, qrUrl: null })
    return { ok: true }
  }

  /** The session is only included once logged in, for Laravel to store (encrypted). */
  function status() {
    const out = { connection: st.connection, me: st.me, hint: st.hint, qr_url: st.qrUrl, last_error: st.lastError }
    if (st.connection === 'open' && client) out.session = client.session.save()
    return out
  }

  return {
    state: st, status, connect, logout, loginQr, loginStart, loginCode, loginPassword, send, getChat, healthCheck,
    allow: (b) => { allowed = new Set((b.allowed_bot_ids ?? []).map(String)); return { ok: true } },
    close: dropClient,
  }
}

/**
 * Every linked account, keyed by the Laravel telegram_accounts id. Routes (all behind the service's bearer secret):
 *   GET  /accounts                       list {id, connection}
 *   GET  /accounts/:id/status            login progress (qr_url, hint) and, once logged in, the session
 *   POST /accounts/:id/login/qr|start|code|password
 *   POST /accounts/:id/connect           { session, allowed_bot_ids } after a restart
 *   POST /accounts/:id/allow             { allowed_bot_ids }
 *   POST /accounts/:id/send|chat         talk to a bot from this account
 *   POST /accounts/:id/logout            auth.LogOut + forget
 */
export function createTelegramPool(opts) {
  const enabled = opts.apiId > 0 && String(opts.apiHash ?? '').length >= 16
  const accounts = new Map()
  const get = (id) => accounts.get(id)
  const ensure = (id) => {
    if (!accounts.has(id)) {
      if (accounts.size >= (opts.maxAccounts ?? 25)) throw opts.httpError(429, 'too_many_accounts', 'Too many Telegram accounts on this service')
      accounts.set(id, createAccount({ ...opts, id, onRevoked: () => {} }))
    }
    return accounts.get(id)
  }
  const known = (id) => {
    const a = get(id)
    if (!a) throw opts.httpError(404, 'unknown_account', 'Unknown account: send its session with /connect')
    return a
  }

  async function handle(method, route, body) {
    if (method === 'GET' && route === '/accounts') {
      return { disabled: !enabled, accounts: [...accounts.entries()].map(([id, a]) => ({ id, connection: a.state.connection })) }
    }
    const m = route.match(/^\/accounts\/(\d+)(\/.*)$/)
    if (!m) throw opts.httpError(404, 'not_found', 'Not found')
    const id = Number(m[1])
    const op = m[2]
    if (!enabled && op !== '/status') throw opts.httpError(400, 'disabled', 'Set TG_API_ID and TG_API_HASH first')
    if (method === 'GET' && op === '/status') return get(id)?.status() ?? { connection: enabled ? 'logged_out' : 'disabled', me: null }
    if (method !== 'POST') throw opts.httpError(404, 'not_found', 'Not found')
    switch (op) {
      case '/login/qr': return ensure(id).loginQr()
      case '/login/start': return ensure(id).loginStart(body)
      case '/login/code': return known(id).loginCode(body)
      case '/login/password': return known(id).loginPassword(body)
      case '/connect': return ensure(id).connect(body)
      case '/allow': return known(id).allow(body)
      case '/send': return known(id).send(body)
      case '/chat': return known(id).getChat(body)
      case '/logout': {
        const r = await known(id).logout()
        accounts.delete(id)
        return r
      }
      default: throw opts.httpError(404, 'not_found', 'Not found')
    }
  }

  /** Tell Laravel the service (re)started so it hands the sessions back. */
  async function boot() {
    if (!enabled) return
    opts.log.info('Telegram account pool ready; asking the bridge for sessions')
    await opts.push({ event: 'boot', update_id: `boot:${Date.now()}` })
    const t = setInterval(() => { for (const a of accounts.values()) a.healthCheck() }, opts.healthEveryMs ?? 10 * 60_000)
    t.unref?.()
  }

  return { boot, handle, accounts, enabled }
}

/**
 * The old single bridge account (data/telegram.session) is retired: end it at Telegram so it disappears from
 * that account's Devices, then delete the file. Its owner can link it again as a normal user.
 */
export async function retireLegacySession(file, { apiId, apiHash, log }) {
  let session = ''
  try { session = (await fsp.readFile(file, 'utf8')).trim() } catch { return false }
  if (!session) { await fsp.rm(file, { force: true }); return true }
  if (!(apiId > 0)) { log.warn('old central Telegram session kept: set TG_API_ID/TG_API_HASH to log it out'); return false }
  const client = new TelegramClient(new StringSession(session), apiId, apiHash, { connectionRetries: 3 })
  client.setLogLevel('error')
  let done = false
  try {
    await client.connect()
    await client.invoke(new Api.auth.LogOut())
    done = true
    log.info('retired the old central Telegram session (logged out)')
  } catch (e) {
    done = isRevokedError(e) // already dead at Telegram: nothing left to end
    if (!done) log.warn({ err: e.errorMessage ?? e.message }, 'could not log out the old central Telegram session; will retry on next start')
  } finally {
    try { await client.disconnect() } catch {}
  }
  // Delete only once the session is surely ended, so it never lingers in that account's Devices list.
  if (done) await fsp.rm(file, { force: true })
  return done
}
