import test from 'node:test'
import assert from 'node:assert/strict'
import { botReactions, buttonLabels, mapEntities, toBotApiMessage, toReactionUpdate, uploadName } from '../src/telegram.js'
import { isOggOpus, oggOpusDuration } from '../src/audio.js'

const base = { id: 42, date: 1765000000, botId: '987654321', username: 'HelperBot', firstName: 'Helper' }

test('text reply from a bot becomes a Bot API private bot message', () => {
  const m = toBotApiMessage({ ...base, text: 'hello', replyTo: 7, entities: [{ className: 'MessageEntityBold', offset: 0, length: 5 }] })
  assert.deepEqual(m.from, { id: 987654321, is_bot: true, username: 'HelperBot', first_name: 'Helper' })
  assert.deepEqual(m.chat, { id: 987654321, type: 'private', username: 'HelperBot' })
  assert.equal(m.text, 'hello'); assert.deepEqual(m.entities, [{ type: 'bold', offset: 0, length: 5 }])
  assert.equal(m.reply_to_message.message_id, 7)
})
test('buttons are appended instead of lost', () => {
  const labels = buttonLabels({ rows: [{ buttons: [{ text: 'Yes' }, { text: 'No' }] }] })
  assert.equal(toBotApiMessage({ ...base, text: 'Continue?', buttons: labels }).text, 'Continue?\n\n[Yes | No]')
})
test('voice note and photo with caption', () => {
  const v = toBotApiMessage({ ...base, media: { kind: 'voice', fileId: 'F', mime: 'audio/ogg', size: 9 } })
  assert.equal(v.voice.file_id, 'F'); assert.equal(v.text, undefined)
  const p = toBotApiMessage({ ...base, text: 'cap', media: { kind: 'photo', fileId: 'P', mime: 'image/jpeg' } })
  assert.equal(p.photo[0].file_id, 'P'); assert.equal(p.caption, 'cap')
})
test('location and unknown entities', () => {
  assert.deepEqual(toBotApiMessage({ ...base, media: { kind: 'location', lat: 1, lng: 2 } }).location, { latitude: 1, longitude: 2 })
  assert.deepEqual(mapEntities([{ className: 'MessageEntityMention', offset: 0, length: 3 }]), [])
})

test('upload names keep a playable extension (GramJS infers the MIME type from it)', () => {
  // Laravel names temp files by UUID, without an extension: that used to turn voice notes into generic files.
  assert.equal(uploadName('3f1c9a2e-0000-4000-8000-000000000000', 'audio/ogg; codecs=opus', 'voice'), '3f1c9a2e-0000-4000-8000-000000000000.ogg')
  assert.equal(uploadName(null, 'audio/ogg; codecs=opus', 'voice'), 'voice.ogg')
  assert.equal(uploadName('note.opus', 'audio/ogg', 'voice'), 'note.ogg')
  assert.equal(uploadName('song.mp3', 'audio/mpeg', 'audio'), 'song.mp3')
  assert.equal(uploadName('abc', 'audio/mp4', 'audio'), 'abc.m4a')
  assert.equal(uploadName('report.pdf', 'application/pdf', 'document'), 'report.pdf')
  assert.equal(uploadName('blob', 'application/x-unknown', 'document'), 'blob.bin')
})

test('ogg/opus duration comes from the last page granule position', () => {
  const page = (granule) => {
    const b = Buffer.alloc(27); b.write('OggS', 0); b.writeBigUInt64LE(BigInt(granule), 6); return b
  }
  assert.equal(oggOpusDuration(Buffer.concat([page(0), Buffer.alloc(50), page(48000 * 7 + 1000)])), 7)
  assert.equal(oggOpusDuration(Buffer.from('not an ogg file')), 0)
})

test('ogg/opus detection reads the container header, not the declared MIME', () => {
  const head = Buffer.alloc(64); head.write('OggS', 0); head.write('OpusHead', 28)
  assert.equal(isOggOpus(head), true)
  const vorbis = Buffer.alloc(64); vorbis.write('OggS', 0); vorbis.write('\x01vorbis', 28, 'latin1')
  assert.equal(isOggOpus(vorbis), false)
  assert.equal(isOggOpus(Buffer.from('ID3 mp3 data .........................................')), false)
})

test('the bot reaction is picked from a message, ignoring our own', () => {
  const emoji = (e) => ({ className: 'ReactionEmoji', emoticon: e })
  assert.deepEqual(botReactions({ results: [{ reaction: emoji('👍'), count: 1 }] }), [{ type: 'emoji', emoji: '👍' }])
  assert.deepEqual(botReactions({ results: [{ reaction: emoji('👍'), count: 1, chosenOrder: 0 }] }), [])
  assert.deepEqual(botReactions({ recentReactions: [{ my: true, reaction: emoji('😂') }, { reaction: emoji('🔥') }] }), [{ type: 'emoji', emoji: '🔥' }])
  assert.deepEqual(botReactions({ results: [{ reaction: { className: 'ReactionCustomEmoji', documentId: 9n }, count: 1 }] }), [{ type: 'custom_emoji', custom_emoji_id: '9' }])
  assert.deepEqual(botReactions(null), [])
})

test('reaction update has the Bot API message_reaction shape', () => {
  const u = toReactionUpdate({ meId: '1', botId: '42', username: 'B', msgId: 7, date: 100, oldReaction: [], newReaction: [{ type: 'emoji', emoji: '👍' }] })
  assert.equal(u.update_id, 'r1:7:100:👍')
  assert.deepEqual(u.message_reaction.chat, { id: 42, type: 'private', username: 'B' })
  assert.equal(u.message_reaction.user.is_bot, true)
  assert.equal(u.message_reaction.message_id, 7)
})
