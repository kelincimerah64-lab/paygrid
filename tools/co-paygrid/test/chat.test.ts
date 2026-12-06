import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createMemory, toWhatsApp } from '../src/chat.ts';
import { wahaClient } from '../src/waha.ts';

test('each chat keeps only its own latest turns, and forgets after an hour of silence', () => {
  let time = 0;
  const memory = createMemory({ turns: 2, ttlMs: 3_600_000, now: () => time });
  memory.add('a', 'q1', 'j1');
  memory.add('a', 'q2', 'j2');
  memory.add('a', 'q3', 'j3');
  memory.add('b', 'lain', 'x');

  assert.deepEqual(memory.get('a').map((t) => t.question), ['q2', 'q3']);
  assert.deepEqual(memory.get('b').map((t) => t.question), ['lain']);
  assert.deepEqual(memory.get('c'), []);

  time = 3_600_001;
  assert.deepEqual(memory.get('a'), []);
});

test('markdown from the model becomes WhatsApp formatting', () => {
  assert.equal(
    toWhatsApp('## Ringkasan\n**Total**: 5\n* satu\n  * dua\n[web](https://x.id) dan `kode`'),
    '*Ringkasan*\n*Total*: 5\n• satu\n  • dua\nweb (https://x.id) dan `kode`',
  );
});

test('a reply quotes the question when asked to, falls back without it, and typing never throws', async () => {
  const calls: Array<{ path: string; body: any }> = [];
  let refuseQuote = false;
  const fetchFn = (async (url: string, init: { body: string }) => {
    const body = JSON.parse(init.body);
    calls.push({ path: url.slice('https://waha.test'.length), body });
    return new Response('{}', { status: (refuseQuote && body.reply_to) || url.endsWith('Typing') ? 500 : 200 });
  }) as unknown as typeof fetch;
  const client = wahaClient({ url: 'https://waha.test', apiKey: 'k', session: 's' }, fetchFn);

  await client.send('120@g.us', 'halo', 'msg-1');
  assert.equal(calls.at(-1)!.body.reply_to, 'msg-1');

  refuseQuote = true;
  await client.send('120@g.us', 'halo', 'msg-2');
  assert.deepEqual(calls.at(-1)!.body, { session: 's', chatId: '120@g.us', text: 'halo' });

  await client.send('120@g.us', '@62811 halo', 'msg-3', ['62811@c.us']);
  assert.deepEqual(calls.at(-1)!.body, { session: 's', chatId: '120@g.us', text: '@62811 halo', mentions: ['62811@c.us'] });

  await client.typing('120@g.us', true);
  await client.typing('120@g.us', false);
  assert.deepEqual(calls.slice(-2).map((c) => c.path), ['/api/startTyping', '/api/stopTyping']);
});
