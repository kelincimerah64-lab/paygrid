import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { createForwarder } from '../src/forwarder.js';
import { createStatus } from '../src/status.js';

const tempFile = () => path.join(mkdtempSync(path.join(tmpdir(), 'alert-status-')), 'status.json');
const read = (file) => JSON.parse(readFileSync(file, 'utf8'));

test('the status file counts results and keeps the latest sent and failed alerts, without numbers', () => {
  const file = tempFile();
  const status = createStatus(file, () => new Date('2026-11-27T05:00:00Z'));
  status.heartbeat(true, ['#hilogate-login']);
  status.record({ result: 'skipped', title: 'Merchant Updated', channel: 'hilogate-login' });
  status.record({ result: 'sent', title: 'User Created', channel: 'hilogate-login' });
  status.record({ result: 'failed', title: 'User Password Reset', channel: 'hilogate-login', error: 'Gagal ke 628123456789@c.us' });
  for (let i = 0; i < 30; i += 1) status.record({ result: 'sent', title: `alert ${i}`, channel: 'x' });

  const saved = read(file);
  assert.deepEqual([saved.sent, saved.failed, saved.skipped], [31, 1, 1]);
  assert.equal(saved.recent.length, 20);
  assert.equal(saved.recent.at(-1).title, 'alert 29');
  assert.equal(saved.connected, true);
  assert.deepEqual(saved.channels, ['#hilogate-login']);
  assert.equal(saved.updatedAt, '2026-11-27T05:00:00.000Z');
  assert.ok(!readFileSync(file, 'utf8').includes('628123456789'));
});

test('counts survive a restart', () => {
  const file = tempFile();
  createStatus(file).record({ result: 'sent', title: 'a', channel: 'x' });
  const again = createStatus(file);
  again.record({ result: 'sent', title: 'b', channel: 'x' });

  assert.equal(read(file).sent, 2);
});

test('the forwarder reports every outcome with the alert title only', async () => {
  const results = [];
  let fail = false;
  const forwarder = createForwarder({
    config: { channelIds: ['1'], keywords: ['alert'] },
    send: async () => { if (fail) throw new Error('mati'); },
    logger: { log() {}, error() {} },
    onResult: (result) => results.push(result),
  });
  const message = (title) => ({ id: title, channelId: '1', channel: { name: 'login' }, embeds: [{ title, description: 'email budi@x.id' }] });

  await forwarder.handle(message('[ALERT] User Created'));
  await forwarder.handle(message('Lain'));
  fail = true;
  await forwarder.handle(message('[ALERT] User Password Reset'));

  assert.deepEqual(results.map((r) => [r.result, r.title, r.channel, r.error]), [
    ['sent', '[ALERT] User Created', 'login', undefined],
    ['skipped', 'Lain', 'login', undefined],
    ['failed', '[ALERT] User Password Reset', 'login', 'mati'],
  ]);
});
