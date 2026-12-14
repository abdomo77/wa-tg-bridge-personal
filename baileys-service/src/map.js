// Pure translation helpers: Baileys message -> Meta Cloud API webhook shape.
// Kept free of socket/IO code so they can be unit tested.

const num = (v) => (v == null ? undefined : typeof v === 'object' && 'toNumber' in v ? v.toNumber() : Number(v))

/** Status enum of proto.WebMessageInfo.Status -> Cloud API status string. */
export function mapStatus(code) {
  switch (code) {
    case 0: return 'failed'
    case 2: return 'sent'
    case 3: return 'delivered'
    case 4:
    case 5: return 'read'
    default: return null
  }
}

/**
 * @param {object} content  message content AFTER normalizeMessageContent()
 * @param {string} type     getContentType(content)
 * @param {object} base     { id, from, timestamp }
 * @param {string|null} mediaId  id of the media file already stored by the service
 * @returns {object|null}   one element of value.messages[] or null to ignore
 */
export function toCloudMessage(content, type, base, mediaId = null) {
  const m = content?.[type]
  const ctx = m?.contextInfo
  const out = { id: base.id, from: base.from, timestamp: String(num(base.timestamp) ?? Math.floor(Date.now() / 1000)) }
  if (ctx?.stanzaId) out.context = { id: ctx.stanzaId }

  switch (type) {
    case 'conversation':
      return { ...out, type: 'text', text: { body: content.conversation ?? '' } }
    case 'extendedTextMessage':
      return { ...out, type: 'text', text: { body: m.text ?? '' } }
    case 'imageMessage':
    case 'videoMessage':
    case 'documentMessage': {
      const t = type.replace('Message', '')
      const media = { id: mediaId, mime_type: m.mimetype ?? undefined }
      if (m.caption) media.caption = m.caption
      if (t === 'document') media.filename = m.fileName ?? undefined
      return { ...out, type: t, [t]: media }
    }
    case 'audioMessage':
      return { ...out, type: 'audio', audio: { id: mediaId, mime_type: m.mimetype ?? 'audio/ogg', voice: !!m.ptt } }
    case 'stickerMessage':
      return { ...out, type: 'sticker', sticker: { id: mediaId, mime_type: m.mimetype ?? 'image/webp', animated: !!m.isAnimated } }
    case 'locationMessage':
    case 'liveLocationMessage':
      return {
        ...out, type: 'location',
        location: { latitude: m.degreesLatitude, longitude: m.degreesLongitude, name: m.name ?? undefined, address: m.address ?? undefined },
      }
    case 'contactMessage':
      return { ...out, type: 'contacts', contacts: [vcardContact(m.displayName, m.vcard)] }
    case 'contactsArrayMessage':
      return { ...out, type: 'contacts', contacts: (m.contacts ?? []).map((c) => vcardContact(c.displayName, c.vcard)) }
    case 'reactionMessage':
      return { ...out, type: 'reaction', reaction: { message_id: m.key?.id, emoji: m.text || undefined } }
    case 'buttonsResponseMessage':
      return { ...out, type: 'button', button: { text: m.selectedDisplayText ?? '' } }
    case 'listResponseMessage':
      return { ...out, type: 'interactive', interactive: { list_reply: { title: m.title ?? '' } } }
    case 'protocolMessage':        // deletes, edits, history sync…
    case 'senderKeyDistributionMessage':
    case 'messageContextInfo':
    case undefined:
      return null
    default:
      return { ...out, type: 'unsupported' }
  }
}

export const MEDIA_TYPES = new Set(['imageMessage', 'videoMessage', 'documentMessage', 'audioMessage', 'stickerMessage'])

function vcardContact(name, vcard = '') {
  const phones = [...String(vcard).matchAll(/TEL[^:]*:([+\d\s-]+)/g)].map((x) => ({ phone: x[1].trim() }))
  return { name: { formatted_name: name || 'Unknown' }, phones }
}

export function webhook(phoneNumberId, value) {
  return {
    object: 'whatsapp_business_account',
    entry: [{ id: 'baileys', changes: [{ field: 'messages', value: { messaging_product: 'whatsapp', metadata: { phone_number_id: phoneNumberId }, ...value } }] }],
  }
}
