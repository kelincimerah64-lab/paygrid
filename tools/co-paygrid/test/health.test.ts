import assert from 'node:assert/strict';
import { mkdtemp, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { healthReport, parseEndpoints } from '../src/health.ts';

const now = new Date('2026-12-06T12:00:00Z');

async function watchFile(overrides: object = {}) {
  const file = path.join(await mkdtemp(path.join(tmpdir(), 'co-health-')), 'status.json');
  await writeFile(file, JSON.stringify({
    updatedAt: '2026-12-06T11:59:00Z', db: { connections: 12, max: 300 }, stuck: 0,
    webhook: { pending: 0 }, alertbot: 'active', problems: [], ...overrides,
  }));
  return file;
}

const answer = (status: number) => (async () => new Response('', { status })) as unknown as typeof fetch;

test('only http(s) addresses with a name are used', () => {
  assert.deepEqual(parseEndpoints('web=https://a.test/, mobile = https://a.test/mobile/login ,x=ftp://a,=https://b,bad'), [
    { name: 'web', url: 'https://a.test/' }, { name: 'mobile', url: 'https://a.test/mobile/login' },
  ]);
  assert.deepEqual(parseEndpoints(undefined), []);
});

test('a healthy web, mobile and server watch say so', async () => {
  const env = { HEALTH_URLS: 'web=https://a.test/,mobile=https://a.test/mobile/login', WATCH_STATUS_FILE: await watchFile() };

  const report = await healthReport(env, now, answer(200));

  assert.match(report, /OK \| web \| HTTP 200/);
  assert.match(report, /OK \| mobile \| HTTP 200/);
  assert.match(report, /tidak ada masalah/);
  assert.match(report, /Koneksi database: 12 dari 300/);
});

test('a redirect is healthy, an error page and a dead address are not', async () => {
  const fetchFn = (async (url: string) => {
    if (url.includes('down')) throw new TypeError('fetch failed');
    return new Response('', { status: url.includes('redirect') ? 302 : 502 });
  }) as unknown as typeof fetch;
  const env = { HEALTH_URLS: 'login=https://a.test/redirect,mobile=https://a.test/mobile,web=https://down.test/' };

  const report = await healthReport(env, now, fetchFn);

  assert.match(report, /OK \| login \| HTTP 302/);
  assert.match(report, /BERMASALAH \| mobile \| HTTP 502/);
  assert.match(report, /MATI \| web \| tidak tersambung/);
});

test('a timeout is named as one', async () => {
  const fetchFn = (async () => { throw Object.assign(new Error('timeout'), { name: 'TimeoutError' }); }) as unknown as typeof fetch;

  const report = await healthReport({ HEALTH_URLS: 'web=https://a.test/' }, now, fetchFn);

  assert.match(report, /MATI \| web \| tidak menjawab dalam 10 detik/);
});

test('problems the server watch found are listed, and an old file is called old', async () => {
  const file = await watchFile({
    updatedAt: '2026-12-06T11:00:00Z', problems: ['db', 'webhook'], db: { connections: 290, max: 300 },
    webhook: { pending: 50, errorMessage: 'Wrong response from the webhook: 502', errorAgeSeconds: 60 },
  });

  const report = await healthReport({ WATCH_STATUS_FILE: file }, now, answer(200));

  assert.match(report, /MASALAH: koneksi database, webhook Telegram/);
  assert.match(report, /290 dari 300/);
  assert.match(report, /50 pesan tertunda, error terbaru: Wrong response/);
  assert.match(report, /TIDAK memperbarui/);
});

test('the free disk is reported in GB, and an older watch script without it is said plainly', async () => {
  const withDisk = await healthReport({ WATCH_STATUS_FILE: await watchFile({ disk: { freeMb: 51200, usedPercent: 63 } }) }, now, answer(200));
  assert.match(withDisk, /Disk server: sisa 50\.0 GB \(63% terpakai\)/);

  const without = await healthReport({ WATCH_STATUS_FILE: await watchFile() }, now, answer(200));
  assert.match(without, /Disk server: belum dilaporkan/);
});

test('missing settings and an unreadable file are said plainly', async () => {
  const empty = await healthReport({}, now, answer(200));
  assert.match(empty, /HEALTH_URLS/);
  assert.match(empty, /WATCH_STATUS_FILE belum diisi/);

  const missing = await healthReport({ WATCH_STATUS_FILE: path.join(tmpdir(), 'tidak-ada-123.json') }, now, answer(200));
  assert.match(missing, /file tidak terbaca \(ENOENT\)/);
});
