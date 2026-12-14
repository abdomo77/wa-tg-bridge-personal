import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chromium } from 'playwright-core';
import { chatUrl, compose, valid } from './sender.mjs';

const p = {
  team: 'T000001',
  channel: 'D000001',
  member: 'U000001',
  thread: '1797000000.123456',
  name: 'helper',
  text: 'hello <@OTHER>\nمرحبا',
};
test('reject invalid chat coordinates and attachment paths', () => {
  assert.ok(valid(p));
  for (const bad of [
    { name: '@all' },
    { team: '../T' },
    { thread: '123' },
    { channel: 'C000001' },
    { file: { name: '../x', mime: 'text/plain', data: 'YQ==' } },
  ]) {
    assert.ok(!valid({ ...p, ...bad }));
  }
});
test('Chromium composes a single verified mention and confirms a new message in the selected thread', async (t) => {
  const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH });
  t.after(() => browser.close());
  const page = await browser.newPage({ permissions: ['clipboard-read', 'clipboard-write'] });
  page.setDefaultTimeout(4000);
  const prefix = p.channel + '-' + p.thread + '-thread-list-Thread_';
  await page.route('**/*', (route) =>
    route.fulfill({
      contentType: 'text/html',
      body: `
    <div id="${prefix}input"><div data-qa="reply_container">
      <div data-qa="texty_input" contenteditable="true" id="editor"></div>
      <input type="checkbox" data-qa="threads_footer_broadcast_checkbox" id="broadcast">
      <input type="file" hidden data-qa="file_upload" onchange="this.hidden=false">
      <button data-qa="texty_send_button" id="send" disabled>Send</button>
    </div></div>
    <button data-qa="tab_complete_ui_item" role="option" id="option">Helper</button>
    <div id="${prefix}1"><div data-qa="message_container" data-msg-ts="1797000001.123456">
    <a class="c-timestamp" href="/archives/x"></a><a data-member-id="U000001"></a></div></div>
    <script>
      option.onclick=()=>{
        if(editor.innerText!=='@helper')return;
        editor.innerHTML='<ts-mention data-id="U000001" contenteditable="false">@Helper</ts-mention> ';
        editor.focus();
        getSelection().selectAllChildren(editor);
        getSelection().collapseToEnd();
        send.disabled=false;
      };
      send.onclick=()=>{
        document.querySelector('[data-msg-ts]').append(editor.innerText);
        document.querySelector('[data-msg-ts]').dataset.msgTs='1797000002.123456';
        send.disabled=true;
      };
    </script>`,
    }),
  );
  await page.goto(chatUrl(p));
  const signal = new AbortController().signal;
  await page.locator('#broadcast').check();
  await assert.rejects(compose(page, p, signal), /broadcast_enabled/);
  await page.locator('#broadcast').uncheck();
  await page.locator('#editor').fill('private draft');
  await assert.rejects(compose(page, p, signal), /draft_present/);
  await page.locator('#editor').fill('');
  assert.equal(
    await compose(page, { ...p, file: { name: 'test.txt', mime: 'text/plain', data: 'YQ==' } }, signal),
    '1797000002.123456',
  );
  assert.match(await page.locator('#editor').innerText(), /hello <@OTHER>/);
});
