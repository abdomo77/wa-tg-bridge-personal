import test from 'node:test'
import assert from 'node:assert/strict'
import { mapStatus, toCloudMessage, webhook } from '../src/map.js'

const base = { id: 'ABC', from: '201001234567', timestamp: 1765000000 }

test('text with reply', () => {
  const m = toCloudMessage({ extendedTextMessage: { text: 'hi', contextInfo: { stanzaId: 'Q1' } } }, 'extendedTextMessage', base)
  assert.deepEqual(m, { id: 'ABC', from: '201001234567', timestamp: '1765000000', context: { id: 'Q1' }, type: 'text', text: { body: 'hi' } })
})
test('voice note', () => {
  const m = toCloudMessage({ audioMessage: { mimetype: 'audio/ogg; codecs=opus', ptt: true } }, 'audioMessage', base, 'MID')
  assert.deepEqual(m.audio, { id: 'MID', mime_type: 'audio/ogg; codecs=opus', voice: true })
})
test('document keeps filename and caption', () => {
  const m = toCloudMessage({ documentMessage: { mimetype: 'application/pdf', fileName: 'a.pdf', caption: 'c' } }, 'documentMessage', base, 'MID')
  assert.equal(m.type, 'document'); assert.equal(m.document.filename, 'a.pdf'); assert.equal(m.document.caption, 'c')
})
test('location', () => {
  const m = toCloudMessage({ locationMessage: { degreesLatitude: 30, degreesLongitude: 31 } }, 'locationMessage', base)
  assert.equal(m.location.latitude, 30)
})
test('protocol messages ignored, unknown -> unsupported', () => {
  assert.equal(toCloudMessage({ protocolMessage: {} }, 'protocolMessage', base), null)
  assert.equal(toCloudMessage({ pollCreationMessage: {} }, 'pollCreationMessage', base).type, 'unsupported')
})
test('contact vcard', () => {
  const m = toCloudMessage({ contactMessage: { displayName: 'Ali', vcard: 'BEGIN:VCARD\nTEL;type=CELL:+20 100 123\nEND:VCARD' } }, 'contactMessage', base)
  assert.deepEqual(m.contacts[0], { name: { formatted_name: 'Ali' }, phones: [{ phone: '+20 100 123' }] })
})
test('status + envelope', () => {
  assert.equal(mapStatus(3), 'delivered'); assert.equal(mapStatus(1), null)
  assert.equal(webhook('baileys', {}).entry[0].changes[0].value.metadata.phone_number_id, 'baileys')
})
