import assert from 'node:assert/strict';
import { test } from 'node:test';
import { groupPoller, wahaClient } from '../src/waha.ts';
import type { IncomingMessage } from '../src/whatsapp.ts';

const config = { url: 'https://waha.test', apiKey: 'secret-key', session: 'co-paygrid' };

/** A fake WAHA: answers by path, and remembers every request. */
function fakeWaha(routes: Record<string, unknown>) {
  const calls: Array<{ url: string; method: string; headers: Record<string, string>; body?: string }> = [];
  const fetchFn = (async (url: string, init: { method: string; headers: Record<string, string>; body?: string }) => {
    calls.push({ url, ...init });
    const key = Object.keys(routes).find((route) => url.slice(config.url.length).startsWith(route));
    return new Response(JSON.stringify(key ? routes[key] : {}), { status: key ? 200 : 404 });
  }) as unknown as typeof fetch;
  return { calls, client: wahaClient(config, fetchFn) };
}

test('only new group messages from other people are passed on, once, oldest first', async () => {
  const startedAt = 1_000_000_000_000;
  const at = startedAt / 1000;
  const { client } = fakeWaha({
    '/api/co-paygrid/chats/': [
      { id: 'b', timestamp: at + 20, participant: '62822@c.us', body: 'kedua' },
      { id: 'a', timestamp: at + 10, participant: '62811@c.us', body: 'pertama' },
      { id: 'old', timestamp: at - 60, participant: '62811@c.us', body: 'sebelum bot jalan' },
      { id: 'me', timestamp: at + 30, fromMe: true, body: 'jawaban bot' },
      { id: 'empty', timestamp: at + 40, participant: '62811@c.us', body: '' },
    ],
  });
  const seen: IncomingMessage[] = [];
  const poll = groupPoller(client, '120@g.us', (message) => seen.push(message), startedAt);

  await poll();
  await poll();

  assert.deepEqual(seen.map((m) => [m.id, m.sender, m.text, m.chat]), [
    ['a', '62811', 'pertama', '120@g.us'],
    ['b', '62822', 'kedua', '120@g.us'],
  ]);
});

test('a lid sender and lid mentions are resolved to phone numbers', async () => {
  const { client } = fakeWaha({
    '/api/co-paygrid/chats/': [
      { id: 'a', timestamp: 2_000, participant: '999@lid', body: '@555 cek', _data: { mentionedJidList: [{ _serialized: '555@lid' }] } },
      { id: 'b', timestamp: 2_001, _data: { author: { _serialized: '404@lid' } }, body: 'halo' },
    ],
    '/api/co-paygrid/lids/999%40lid': { lid: '999@lid', pn: '62811@c.us' },
    '/api/co-paygrid/lids/555%40lid': { lid: '555@lid', pn: '62800@c.us' },
  });
  const seen: IncomingMessage[] = [];

  await groupPoller(client, '120@g.us', (message) => seen.push(message), 1_000_000)();

  assert.equal(seen[0].sender, '62811');
  assert.deepEqual(seen[0].mentions, ['555', '62800']);
  // An unresolved lid has no phone number, so it matches no member.
  assert.equal(seen[1].sender, '');
});

test('the bot ids come from the session, and a session that is not WORKING is an error', async () => {
  const working = fakeWaha({
    '/api/sessions/co-paygrid': { status: 'WORKING', me: { id: '62800@c.us' } },
    '/api/co-paygrid/lids/pn/62800': { lid: '555@lid', pn: '62800@c.us' },
  });
  assert.deepEqual(await working.client.botIds(), ['62800', '555']);

  const waiting = fakeWaha({ '/api/sessions/co-paygrid': { status: 'SCAN_QR_CODE' } });
  await assert.rejects(waiting.client.botIds(), /SCAN_QR_CODE/);
});

test('a reply is sent with the session and API key, and a refusal never contains the key', async () => {
  const ok = fakeWaha({ '/api/sendText': {} });
  await ok.client.send('120@g.us', 'halo');
  assert.equal(ok.calls[0].url, 'https://waha.test/api/sendText');
  assert.equal(ok.calls[0].headers['X-Api-Key'], 'secret-key');
  assert.deepEqual(JSON.parse(ok.calls[0].body!), { session: 'co-paygrid', chatId: '120@g.us', text: 'halo' });

  const refused = fakeWaha({});
  await assert.rejects(refused.client.send('120@g.us', 'halo'), (error: Error) => /404/.test(error.message) && !error.message.includes('secret-key'));
});
