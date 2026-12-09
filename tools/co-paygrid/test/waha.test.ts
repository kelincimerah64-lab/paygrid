import assert from 'node:assert/strict';
import { test } from 'node:test';
import { chatPoller, wahaClient } from '../src/waha.ts';
import type { IncomingMessage, WahaMessage } from '../src/whatsapp.ts';

const config = { url: 'https://waha.test', apiKey: 'secret-key', session: 'co-paygrid' };
const OVERVIEW = '/api/co-paygrid/chats/overview';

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

const chats = (...entries: Array<[string, Partial<WahaMessage>]>) =>
  entries.map(([id, lastMessage]) => ({ id, lastMessage }));

/** Polls once for each overview, as if the chats changed in between. */
async function receive(allowed: Map<string, string>, overviews: unknown[][], startedAt = 1_000_000, routes: Record<string, unknown> = {}) {
  let round = 0;
  const { client } = fakeWaha(routes);
  const seen: IncomingMessage[] = [];
  const poll = chatPoller({ ...client, lastMessages: async () => overviews[round++] as never }, allowed, (m) => seen.push(m), startedAt);
  for (let i = 0; i < overviews.length; i++) await poll();
  return seen;
}

test('only new messages from other people in allowed chats are passed on, once, and answered at the mapped chat', async () => {
  const at = 2_000;
  const allowed = new Map([['120@g.us', '120@g.us'], ['999@lid', '62811@c.us']]);
  const first = chats(
    ['120@g.us', { id: 'g1', timestamp: at, participant: '62822@c.us', body: 'di grup' }],
    ['999@lid', { id: 'p1', timestamp: at, from: '62811@c.us', body: 'japri' }],
    ['777@lid', { id: 'x1', timestamp: at, from: '777@lid', body: 'orang lain' }],
  );
  const second = chats(
    ['120@g.us', { id: 'g2', timestamp: at + 5, fromMe: true, body: 'jawaban bot' }],
    ['999@lid', { id: 'p2', timestamp: at - 3_000, from: '62811@c.us', body: 'sebelum bot jalan' }],
  );

  const seen = await receive(allowed, [first, first, second]);

  assert.deepEqual(seen.map((m) => [m.id, m.sender, m.text, m.chat]), [
    ['g1', '62822', 'di grup', '120@g.us'],
    ['p1', '62811', 'japri', '62811@c.us'],
  ]);
});

test('a picture without a caption is passed on with a way to download it, an empty message that is not a picture is not', async () => {
  const at = 2_000;
  const allowed = new Map([['120@g.us', '120@g.us'], ['130@g.us', '130@g.us']]);
  const overview = chats(
    ['120@g.us', { id: 'i1', timestamp: at, participant: '62822@c.us', body: '', hasMedia: true, _data: { type: 'image', mimetype: 'image/jpeg' } }],
    ['130@g.us', { id: 'e1', timestamp: at, participant: '62822@c.us', body: '', hasMedia: false, _data: { type: 'ciphertext' } }],
  );

  const seen = await receive(allowed, [overview]);

  assert.deepEqual(seen.map((m) => [m.id, m.text, typeof m.image]), [['i1', '', 'function']]);
});

test('a picture is downloaded from the configured WAHA address, not from the internal one in its url', async () => {
  const calls: Array<{ url: string; key?: string }> = [];
  const fetchFn = (async (url: string, init: { headers: Record<string, string> }) => {
    calls.push({ url, key: init.headers['X-Api-Key'] });
    return url.includes('/messages/')
      ? new Response(JSON.stringify({ media: { url: 'http://127.0.0.1:3000/api/files/co-paygrid/x.jpeg', mimetype: 'image/jpeg' } }))
      : new Response(Buffer.from([1, 2, 3]));
  }) as unknown as typeof fetch;

  const image = await wahaClient(config, fetchFn).image('120@g.us', 'false_120@g.us_ABC_62822@c.us');

  assert.deepEqual(image, { mimetype: 'image/jpeg', data: Buffer.from([1, 2, 3]) });
  assert.equal(calls[0].url, 'https://waha.test/api/co-paygrid/chats/120%40g.us/messages/false_120%40g.us_ABC_62822%40c.us?downloadMedia=true');
  assert.deepEqual(calls[1], { url: 'https://waha.test/api/files/co-paygrid/x.jpeg', key: 'secret-key' });
});

test('a file that is not a picture, is too big, or cannot be downloaded is not used', async () => {
  const answer = (mimetype: string, file: () => Response) => (async (url: string) =>
    url.includes('/messages/') ? new Response(JSON.stringify({ media: { url: '/api/files/x', mimetype } })) : file()) as unknown as typeof fetch;
  const download = (fetchFn: typeof fetch) => wahaClient(config, fetchFn).image('120@g.us', 'id');

  assert.equal(await download(answer('application/pdf', () => new Response('pdf'))), null);
  assert.equal(await download(answer('image/jpeg', () => new Response(Buffer.alloc(5 * 1024 * 1024 + 1)))), null);
  assert.equal(await download(answer('image/jpeg', () => new Response('', { status: 404 }))), null);
  assert.equal(await wahaClient(config, (async () => new Response(JSON.stringify({ media: null }))) as unknown as typeof fetch).image('120@g.us', 'id'), null);
});

test('a lid sender and lid mentions are resolved to phone numbers', async () => {
  const allowed = new Map([['120@g.us', '120@g.us']]);
  const seen = await receive(allowed, [
    chats(['120@g.us', { id: 'a', timestamp: 2_000, participant: '999@lid', body: '@555 cek', _data: { mentionedJidList: [{ _serialized: '555@lid' }] } }]),
    chats(['120@g.us', { id: 'b', timestamp: 2_001, _data: { author: { _serialized: '404@lid' } }, body: 'halo' }]),
  ], 1_000_000, {
    '/api/co-paygrid/lids/999%40lid': { lid: '999@lid', pn: '62811@c.us' },
    '/api/co-paygrid/lids/555%40lid': { lid: '555@lid', pn: '62800@c.us' },
  });

  assert.equal(seen[0].sender, '62811');
  assert.deepEqual(seen[0].mentions, ['555', '62800']);
  // An unresolved lid has no phone number, so it matches no member.
  assert.equal(seen[1].sender, '');
});

test('when the lid lookup fails, the phone number comes from the contact lookup', async () => {
  const { client } = fakeWaha({ '/api/contacts?contactId=999%40lid': { id: '62811@c.us', pushname: 'Michael' } });
  assert.equal(await client.toPhone('999@lid'), '62811');
  // A contact that is still a lid has no number.
  const unresolved = fakeWaha({ '/api/contacts': { id: '555@lid' } });
  assert.equal(await unresolved.client.toPhone('555@lid'), '');
});

test('the author and text of a replied-to message are read, in either WAHA shape', async () => {
  const group = (message: Partial<WahaMessage>) => chats(['120@g.us', { participant: '62811@c.us', ...message }]);
  const seen = await receive(new Map([['120@g.us', '120@g.us']]), [
    group({ id: 'a', timestamp: 2_000, body: 'kenapa?', replyTo: { participant: '555@lid', body: 'Ada 6 jadwal.' } }),
    group({ id: 'b', timestamp: 2_001, body: 'terus?', _data: { quotedParticipant: { _serialized: '62800@c.us' }, quotedMsg: { body: 'Siap.' } } }),
    group({ id: 'c', timestamp: 2_002, body: 'biasa' }),
  ], 1_000_000, { '/api/co-paygrid/lids/555%40lid': { lid: '555@lid', pn: '62800@c.us' } });

  assert.deepEqual(seen.map((m) => [m.quotedAuthor, m.quotedText]), [
    [['555', '62800'], 'Ada 6 jadwal.'],
    [['62800'], 'Siap.'],
    [[], ''],
  ]);
});

test('learning a phone number maps its lid, even when WAHA cannot resolve lids', async () => {
  const { client, calls } = fakeWaha({ '/api/contacts/check-exists': { numberExists: true, chatId: '999@lid' } });

  assert.equal(await client.learn('62811'), '999@lid');
  assert.equal(await client.toPhone('999@lid'), '62811');
  assert.equal(calls.length, 1);
  assert.ok(calls[0].url.endsWith('/api/contacts/check-exists?phone=62811&session=co-paygrid'));
});

test('the chat overview is read for the last message of each chat', async () => {
  const { client } = fakeWaha({ [OVERVIEW]: [{ id: { _serialized: '120@g.us' }, lastMessage: { id: 'a' } }] });

  assert.deepEqual(await client.lastMessages(), [{ id: { _serialized: '120@g.us' }, lastMessage: { id: 'a' } }]);
});

test('the bot ids come from the session, and a session that is not WORKING is an error', async () => {
  const working = fakeWaha({
    '/api/sessions/co-paygrid': { status: 'WORKING', me: { id: '62800@c.us' } },
    '/api/contacts/check-exists': { numberExists: true, chatId: '555@lid' },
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
