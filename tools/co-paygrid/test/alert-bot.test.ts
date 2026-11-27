import assert from 'node:assert/strict';
import { mkdtemp, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { alertBotReport } from '../src/alert-bot.ts';

const now = new Date('2026-11-27T05:00:00Z');

async function statusFile(updatedAt: string) {
  const file = path.join(await mkdtemp(path.join(tmpdir(), 'alert-bot-')), 'status.json');
  await writeFile(file, JSON.stringify({
    countingSince: '2026-11-27T04:00:00Z', startedAt: '2026-11-27T04:00:00Z', updatedAt, connected: true,
    channels: ['#hilogate-login'], sent: 2, failed: 1, skipped: 400,
    recent: [
      { at: '2026-11-27T04:30:00Z', result: 'sent', channel: 'hilogate-login', title: '[ALERT] User Created' },
      { at: '2026-11-27T04:40:00Z', result: 'failed', channel: 'hilogate-login', title: '[ALERT] User Password Reset', error: 'WAHA 500' },
    ],
  }));
  return file;
}

test('a fresh status file reports a running bot, its counts, and the latest alerts in WIB', async () => {
  const report = await alertBotReport({ ALERT_STATUS_FILE: await statusFile('2026-11-27T04:59:30Z') }, now);

  assert.match(report, /BERJALAN/);
  assert.match(report, /terkirim 2, gagal 1, dilewati 400/);
  assert.match(report, /#hilogate-login/);
  assert.match(report, /11:40:00 WIB \| failed \| .*User Password Reset \| WAHA 500/);
});

test('an old status file means the bot is not running', async () => {
  const report = await alertBotReport({ ALERT_STATUS_FILE: await statusFile('2026-11-27T04:00:00Z') }, now);

  assert.match(report, /TIDAK BERJALAN/);
});

test('without a status file it says so, and asks WAHA for the sending session', async () => {
  const asked: string[] = [];
  const fetchFn = (async (url: string) => {
    asked.push(url);
    return new Response(JSON.stringify({ status: 'WORKING', me: { id: '628123456789@c.us' } }));
  }) as unknown as typeof fetch;

  const report = await alertBotReport({ WAHA_URL: 'https://waha.test', WAHA_API_KEY: 'k' }, now, fetchFn);

  assert.match(report, /ALERT_STATUS_FILE/);
  assert.equal(asked[0], 'https://waha.test/api/sessions/Alert_Wa');
  assert.match(report, /Sesi WhatsApp Alert_Wa: WORKING/);
  assert.ok(!report.includes('628123456789'));
});
