const id = /^[UW][A-Z0-9]{6,11}$/;
const timestamp = /^\d{9,11}\.\d{6}$/;
export function valid(p) {
  return (
    p &&
    /^T[A-Z0-9]{5,15}$/.test(p.team) &&
    /^D[A-Z0-9]{5,15}$/.test(p.channel) &&
    id.test(p.member) &&
    timestamp.test(p.thread) &&
    typeof p.name === 'string' &&
    /^[\p{L}\p{N}_.-]{1,80}$/u.test(p.name) &&
    typeof p.text === 'string' &&
    p.text.length <= 39000 &&
    (!p.file ||
      (typeof p.file.data === 'string' &&
        p.file.data.length > 0 &&
        typeof p.file.name === 'string' &&
        !/[\/\\\x00-\x1f]/.test(p.file.name) &&
        /^[\w.+-]+\/[\w.+-]+$/.test(p.file.mime)))
  );
}

export function chatUrl(p) {
  return (
    'https://app.slack.com/client/' +
    p.team +
    '/' +
    p.channel +
    '/thread/' +
    p.channel +
    '-' +
    p.thread +
    '/' +
    p.thread
  );
}

export async function compose(page, p, signal) {
  const prefix = p.channel + '-' + p.thread + '-thread-list-';
  const panel = page.locator('[id^="' + prefix + '"][id$="_input"] [data-qa="reply_container"]');
  const editor = panel.locator('[data-qa="texty_input"][contenteditable=true]');
  await editor.waitFor({ timeout: 17000 });
  const expected = '/client/' + p.team + '/' + p.channel;
  function checkRoute() {
    const url = new URL(page.url());
    if (
      url.origin !== 'https://app.slack.com' ||
      !(url.pathname === expected || url.pathname.startsWith(expected + '/'))
    ) {
      throw Error('wrong_chat');
    }
  }
  checkRoute();
  if (
    (await editor.innerText()).trim() ||
    (await panel
      .locator(
        'ts-mention,[data-qa="file_preview"],[data-qa="file_upload_preview"],[data-qa="file_thumbnail"]',
      )
      .count())
  ) {
    throw Error('draft_present');
  }
  const broadcast = panel.locator('[data-qa="threads_footer_broadcast_checkbox"]');
  if ((await broadcast.count()) && (await broadcast.isChecked())) throw Error('broadcast_enabled');
  const send = panel.locator('button[data-qa="texty_send_button"]');
  if (await send.isEnabled()) throw Error('draft_present');
  await editor.click();
  await editor.pressSequentially('@' + p.name, { delay: 28 });
  const options = page.locator('[data-qa="tab_complete_ui_item"][role=option]');
  await options.first().waitFor();
  const option = options.filter({ hasText: new RegExp(p.name.replaceAll('.', '\\.'), 'i') });
  if ((await option.count()) === 1) await option.click();
  else if ((await options.count()) === 1) await options.click();
  else throw Error('ambiguous_mention');
  const mention = editor.locator('ts-mention[data-id="' + p.member + '"]');
  await mention.waitFor({ timeout: 3000 });
  if (p.text) {
    // Paste plain text in one operation. Never interpret forwarded text as key presses.
    await page.evaluate((text) => navigator.clipboard.writeText(text), p.text);
    await editor.press('ControlOrMeta+v');
    await page.evaluate(() => navigator.clipboard.writeText(''));
  }
  if (p.file) {
    await panel.locator('input[data-qa=file_upload]').setInputFiles({
      name: p.file.name,
      mimeType: p.file.mime,
      buffer: Buffer.from(p.file.data, 'base64'),
    });
    await panel
      .locator(
        '[data-qa*="file"]:visible, [data-qa*="attachment"]:visible, [aria-label*="Remove file"]:visible',
      )
      .first()
      .waitFor();
  }
  const normalize = (text) => text.replace(/\s+/gu, ' ').trim();
  const label = await mention.innerText();
  if (
    normalize(await editor.innerText()) !== normalize(label + ' ' + p.text) ||
    (await editor.locator('ts-mention').count()) !== 1
  ) {
    throw Error('draft_mismatch');
  }
  const messages = page.locator('[id^="' + prefix + '"] [data-qa=message_container][data-msg-ts]');
  const before = await messages.evaluateAll(
    (nodes) =>
      nodes
        .map((n) => n.dataset.msgTs)
        .sort()
        .pop() || '0',
  );
  checkRoute();
  if ((await broadcast.count()) && (await broadcast.isChecked())) throw Error('broadcast_enabled');
  if (normalize(await editor.innerText()) !== normalize(label + ' ' + p.text) || !(await mention.isVisible()))
    throw Error('draft_mismatch');
  if (signal.aborted) throw Error('aborted');
  await send.click({ timeout: 10000 });
  const sent = await page.waitForFunction(
    ({ prefix, member, before, text }) => {
      const nodes = document.querySelectorAll(
        '[id^="' + prefix + '"] [data-qa=message_container][data-msg-ts]',
      );
      for (const node of nodes) {
        if (
          node.dataset.msgTs > before &&
          /^\d{9,11}\.\d{6}$/.test(node.dataset.msgTs) &&
          node.getAttribute('data-qa-placeholder') !== 'true' &&
          (!text || node.innerText.replace(/\s+/gu, ' ').includes(text)) &&
          node.querySelector('[data-member-id="' + member + '"]') &&
          node.querySelector('a.c-timestamp[href*="/archives/"]')
        ) {
          return node.dataset.msgTs;
        }
      }
      return false;
    },
    { prefix, member: p.member, before, text: normalize(p.text).slice(0, 50) },
    { timeout: 15000 },
  );
  return sent.jsonValue();
}
