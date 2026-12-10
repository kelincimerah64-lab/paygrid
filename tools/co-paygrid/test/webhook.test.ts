import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import type { AddressInfo } from 'node:net';
import { test } from 'node:test';
import { chatPoller } from '../src/waha.ts';
import { validSignature, webhookServer } from '../src/webhook.ts';
import type { IncomingMessage, WahaMessage } from '../src/whatsapp.ts';

const KEY = 'hmac-key';
const sign = (body: string, key = KEY) => createHmac('sha512', key).update(body).digest('hex');

test('only the body signed with the key is accepted', () => {
  assert.equal(validSignature('{"a":1}', KEY, sign('{"a":1}')), true);
  assert.equal(validSignature('{"a":2}', KEY, sign('{"a":1}')), false);
  assert.equal(validSignature('{"a":1}', KEY, sign('{"a":1}', 'other')), false);
  assert.equal(validSignature('{"a":1}', KEY, ''), false);
});

/** Starts the receiver on a free port, posts events to it, and returns what reached `deliver`. */
async function post(events: Array<{ body: unknown; signature?: string }>) {
  const delivered: Array<[string, WahaMessage]> = [];
  const server = webhookServer({ port: 0, key: KEY, session: 'co-paygrid', deliver: async (chat, raw) => void delivered.push([chat, raw]) });
  await new Promise((resolve) => server.once('listening', resolve));
  const statuses: number[] = [];
  for (const { body, signature } of events) {
    const text = JSON.stringify(body);
    const response = await fetch(`http://127.0.0.1:${(server.address() as AddressInfo).port}/webhook`, {
      method: 'POST',
      headers: { 'X-Webhook-Hmac': signature ?? sign(text) },
      body: text,
    });
    statuses.push(response.status);
  }
  await new Promise((resolve) => setTimeout(resolve, 50));
  server.close();
  return { delivered, statuses };
}

const message = { id: 'false_120@g.us_AB_1@lid', timestamp: 2_000, from: '120@g.us', participant: '62822@c.us', body: 'update saldo' };

test('a signed message event of this session is delivered with its chat; other events, sessions and signatures are not', async () => {
  const { delivered, statuses } = await post([
    { body: { event: 'message', session: 'co-paygrid', payload: message } },
    { body: { event: 'message', session: 'other-session', payload: message } },
    { body: { event: 'session.status', session: 'co-paygrid', payload: {} } },
    { body: { event: 'message', session: 'co-paygrid', payload: { ...message, id: 'forged' } }, signature: sign('x') },
  ]);

  assert.deepEqual(statuses, [200, 200, 200, 401]);
  assert.deepEqual(delivered.map(([chat, raw]) => [chat, raw.id]), [['120@g.us', message.id]]);
});

test('a message that arrives by webhook and by poll is handled once, even if the poll names it differently', async () => {
  const allowed = new Map([['120@g.us', '120@g.us']]);
  const handled: IncomingMessage[] = [];
  const poll = chatPoller(
    { toPhone: async (jid: string) => jid.split('@')[0], lastMessages: async () => [{ id: '120@g.us', lastMessage: { ...message, id: 'another-id-for-the-same-message' } }] },
    allowed,
    (m) => handled.push(m),
    1_000_000,
  );

  await poll.deliver('120@g.us', message);
  await poll.deliver('120@g.us', message);
  await poll();
  await poll.deliver('999@g.us', { ...message, id: 'elsewhere' });

  assert.equal(handled.length, 1);
  assert.equal(handled[0].text, 'update saldo');
});

test('two messages in one chat within a poll interval are both handled when they come by webhook', async () => {
  const handled: string[] = [];
  const poll = chatPoller({ toPhone: async () => '', lastMessages: async () => [] }, new Map([['120@g.us', '120@g.us']]), (m) => handled.push(m.text), 1_000_000);

  await poll.deliver('120@g.us', { ...message, id: 'one', body: 'laporan 1' });
  await poll.deliver('120@g.us', { ...message, id: 'two', body: 'laporan 2' });

  assert.deepEqual(handled, ['laporan 1', 'laporan 2']);
});
