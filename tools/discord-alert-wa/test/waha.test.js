import assert from 'node:assert/strict';
import { test } from 'node:test';
import { sendWhatsApp } from '../src/waha.js';

const config = {
  wahaUrl: 'http://waha.example:3000',
  wahaApiKey: 'SECRET-KEY-123',
  wahaSession: 'default',
  waTargets: ['1203630@g.us'],
  retries: 3,
  retryDelayMs: 10,
};
const quietLogger = { warn() {} };
const noSleep = async () => {};

const reply = (status, body) => ({ ok: status >= 200 && status < 300, status, text: async () => JSON.stringify(body) });

test('a successful send is one JSON request with the API key, the session and the group as chatId', async () => {
  const calls = [];
  const fetchImpl = async (url, options) => {
    calls.push({ url, options });
    return reply(201, { id: 'true_1203630@g.us_ABC' });
  };

  const result = await sendWhatsApp('halo', config, { fetchImpl, sleep: noSleep, logger: quietLogger });

  assert.equal(result[0].id, 'true_1203630@g.us_ABC');
  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, 'http://waha.example:3000/api/sendText');
  assert.equal(calls[0].options.method, 'POST');
  assert.equal(calls[0].options.headers['X-Api-Key'], 'SECRET-KEY-123');
  assert.equal(calls[0].options.headers['Content-Type'], 'application/json');
  assert.deepEqual(JSON.parse(calls[0].options.body), { session: 'default', chatId: '1203630@g.us', text: 'halo' });
});

test('a failure is retried and the send succeeds on a later attempt', async () => {
  let call = 0;
  const fetchImpl = async () => {
    call += 1;
    if (call === 1) throw new Error('koneksi putus');
    if (call === 2) return reply(500, { message: 'session not ready' });
    return reply(201, { id: 'ok' });
  };

  const result = await sendWhatsApp('halo', config, { fetchImpl, sleep: noSleep, logger: quietLogger });

  assert.equal(result[0].id, 'ok');
  assert.equal(call, 3);
});

test('after the first attempt plus 3 retries the error is thrown, and it never contains the API key', async () => {
  let call = 0;
  const waits = [];
  const fetchImpl = async () => {
    call += 1;
    return reply(422, { message: 'Session is not WORKING' });
  };

  await assert.rejects(
    () => sendWhatsApp('halo', config, { fetchImpl, sleep: async (ms) => waits.push(ms), logger: quietLogger }),
    (error) => {
      assert.match(error.message, /HTTP 422/);
      assert.match(error.message, /not WORKING/);
      assert.ok(!error.message.includes('SECRET-KEY-123'));
      return true;
    },
  );

  assert.equal(call, 4);
  assert.deepEqual(waits, [10, 20, 30]);
});

test('every recipient gets the message, and one failing recipient does not stop the others', async () => {
  const sentTo = [];
  const fetchImpl = async (url, options) => {
    const { chatId } = JSON.parse(options.body);
    sentTo.push(chatId);
    return chatId === 'a@c.us' ? reply(500, { message: 'nomor ditolak' }) : reply(201, { id: 'ok' });
  };

  await assert.rejects(
    () => sendWhatsApp('halo', { ...config, retries: 0, waTargets: ['a@c.us', 'b@c.us'] }, { fetchImpl, sleep: noSleep, logger: quietLogger }),
    /Gagal ke 1 dari 2 tujuan\. a@c\.us/,
  );

  assert.deepEqual(sentTo, ['a@c.us', 'b@c.us']);
});

test('a non-JSON error page is reported with its HTTP code', async () => {
  const badGateway = async () => ({ ok: false, status: 502, text: async () => '<html>Bad gateway</html>' });

  await assert.rejects(() => sendWhatsApp('halo', { ...config, retries: 0 }, { fetchImpl: badGateway, sleep: noSleep, logger: quietLogger }), /HTTP 502/);
});
