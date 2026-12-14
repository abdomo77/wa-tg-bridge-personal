import test from 'node:test'
import assert from 'node:assert/strict'
import { createAccount, createTelegramPool, isRevokedError, qrLoginUrl, shouldForward } from '../src/telegram.js'

const httpError = (status, code, message) => Object.assign(new Error(message), { status, code })
const log = { info() {}, warn() {}, error() {}, debug() {} }
const base = { apiId: 12345, apiHash: '00000000000000000000', log, httpError, settleMs: 0, maxSettleMs: 0, sendGapMs: 0, storeMedia: async () => 'm', readMedia: async () => null }

/** A GramJS client stand-in: records handlers and sends, authorizes any non-empty session. */
function fakeClient(session) {
  const handlers = []
  return {
    handlers,
    sent: [],
    session: { save: () => session || 'NEW-SESSION' },
    setLogLevel() {},
    async connect() {},
    async disconnect() {},
    async checkAuthorization() { return session === 'GOOD' },
    async getMe() { return { id: 7123n, username: 'alice', firstName: 'Alice' } },
    addEventHandler(fn) { handlers.push(fn) },
    async getEntity(t) { return String(t).toLowerCase() === '@helperbot_telegram_bot' ? { id: 555n, bot: true, username: 'helperbot_telegram_bot' } : { id: 9n, bot: false } },
    async sendMessage(entity, opts) { this.sent.push({ to: entity.username, text: opts.message }); return { id: 77, date: 1 } },
  }
}

test('only private messages from allowed bots may be forwarded', () => {
  const allowed = new Set(['555'])
  assert.equal(shouldForward({ isPrivate: true, senderIsBot: true, senderId: 555n }, allowed), true)
  assert.equal(shouldForward({ isPrivate: true, senderIsBot: true, senderId: 999n }, allowed), false) // other bot
  assert.equal(shouldForward({ isPrivate: true, senderIsBot: false, senderId: 555n }, allowed), false) // a person
  assert.equal(shouldForward({ isPrivate: false, senderIsBot: true, senderId: 555n }, allowed), false) // group / channel
})

test('QR login links are tg://login with a base64url token', () => {
  assert.equal(qrLoginUrl(Buffer.from([251, 255, 1])), 'tg://login?token=-_8B')
})

test('revocation errors are recognised', () => {
  assert.equal(isRevokedError({ errorMessage: 'AUTH_KEY_UNREGISTERED' }), true)
  assert.equal(isRevokedError({ errorMessage: 'FLOOD_WAIT_3' }), false)
})

test('a connected account forwards bot replies with its account id, and nothing else', async () => {
  const pushed = []
  let client
  const acc = createAccount({ ...base, id: 3, push: async (p) => pushed.push(p), makeClient: (s) => (client = fakeClient(s)) })
  assert.deepEqual(await acc.connect({ session: 'GOOD', allowed_bot_ids: ['555'] }), { connection: 'open' })
  assert.equal(acc.status().session, 'GOOD')

  const msg = (senderId, bot, text) => ({
    id: 10, date: 1, message: text, isPrivate: true, entities: [],
    getSender: async () => ({ id: BigInt(senderId), bot, username: bot ? 'helperbot_telegram_bot' : 'friend', firstName: 'X' }),
  })
  await client.handlers[0]({ message: msg(555, true, 'hello') })
  await client.handlers[0]({ message: msg(42, false, 'private chat with a friend') })
  await client.handlers[0]({ message: msg(999, true, 'some other bot') })
  await new Promise((ok) => setTimeout(ok, 20))

  assert.equal(pushed.length, 1)
  assert.equal(pushed[0].account_id, 3)
  assert.equal(pushed[0].update_id, 'u7123:10')
  assert.equal(pushed[0].message.text, 'hello')
})

test('an invalid session is reported as revoked to the bridge', async () => {
  const pushed = []
  const acc = createAccount({ ...base, id: 4, push: async (p) => pushed.push(p), makeClient: fakeClient })
  assert.deepEqual(await acc.connect({ session: 'EXPIRED', allowed_bot_ids: [] }), { connection: 'revoked' })
  assert.deepEqual(pushed, [{ account_id: 4, event: 'revoked', reason: 'session_invalid' }])
  await assert.rejects(acc.send({ to: '@helperbot_telegram_bot', type: 'text', text: 'x' }), { code: 'session_revoked' })
})

test('the pool routes per account and asks for unknown sessions', async () => {
  const pool = createTelegramPool({ ...base, push: async () => {}, makeClient: fakeClient })
  await assert.rejects(pool.handle('POST', '/accounts/9/send', { to: '@helperbot_telegram_bot', type: 'text', text: 'hi' }), { status: 404, code: 'unknown_account' })
  assert.equal((await pool.handle('GET', '/accounts/9/status', {})).connection, 'logged_out')

  await pool.handle('POST', '/accounts/9/connect', { session: 'GOOD', allowed_bot_ids: ['555'] })
  const sent = await pool.handle('POST', '/accounts/9/send', { to: '@helperbot_telegram_bot', type: 'text', text: 'hi' })
  assert.deepEqual(sent.chat, { id: 555, type: 'private', username: 'helperbot_telegram_bot' })
  await assert.rejects(pool.handle('POST', '/accounts/9/send', { to: '@friend', type: 'text', text: 'hi' }), { code: 'forbidden' })
  assert.deepEqual((await pool.handle('GET', '/accounts', {})).accounts, [{ id: 9, connection: 'open' }])

  await pool.handle('POST', '/accounts/9/logout', {})
  assert.deepEqual((await pool.handle('GET', '/accounts', {})).accounts, [])
})
