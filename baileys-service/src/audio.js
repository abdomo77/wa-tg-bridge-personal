// Voice-note helpers shared by both directions (WhatsApp and Telegram voice notes are both Ogg/Opus).

/** True when the buffer is an Ogg container carrying Opus audio (what both apps play as a voice note). */
export function isOggOpus(buf) {
  return buf.length > 36 && buf.subarray(0, 4).toString('latin1') === 'OggS' && buf.subarray(28, 36).toString('latin1') === 'OpusHead'
}

/** Duration in whole seconds of an Ogg/Opus file (WhatsApp voice notes), from the last page's granule position. */
export function oggOpusDuration(buf) {
  const i = buf.lastIndexOf(Buffer.from('OggS'))
  if (i < 0 || i + 14 > buf.length) return 0
  const granule = Number(buf.readBigUInt64LE(i + 6))
  return granule > 0 && granule < 48000 * 86400 ? Math.max(1, Math.round(granule / 48000)) : 0
}

/** MIME WhatsApp requires for a playable voice note: without the codecs parameter phones never show it. */
export const WA_VOICE_MIME = 'audio/ogg; codecs=opus'
