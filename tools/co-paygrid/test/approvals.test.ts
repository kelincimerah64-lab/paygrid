import assert from 'node:assert/strict';
import { mkdtemp, readFile, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { restartAlertBot } from '../src/actions.ts';
import { createApprovals } from '../src/approvals.ts';
import type { Member } from '../src/config.ts';
import { RequestStore } from '../src/requests.ts';
import type { IncomingMessage } from '../src/whatsapp.ts';

const folder = () => mkdtemp(path.join(tmpdir(), 'approvals-'));
const owner: Member = { name: 'Farrel', role: 'pemilik' };
const colleague: Member = { name: 'Edo', role: 'atasan' };
const from = (chat: string, sender: string): IncomingMessage =>
  ({ id: '1', chat, sender, fromMe: false, text: '', mentions: [], quotedAuthor: [] });
const ownerChat = from('62811@c.us', '62811');

async function setup() {
  const sent: Array<[string, string]> = [];
  const runs: string[] = [];
  const handle = createApprovals({
    store: new RequestStore(path.join(await folder(), 'requests.json')),
    owners: ['62811'],
    send: async (chat, text) => { sent.push([chat, text]); },
    run: async (code) => { runs.push(code); return { ok: true, text: 'Bot alert sudah menyala lagi.' }; },
  });
  const code = () => sent.map(([, text]) => text.match(/approve ([A-Z0-9]{4})/)?.[1]).find(Boolean)!;
  return { sent, runs, handle, code };
}

test('a restart asked in the group runs only after the owner approves in private, once', async () => {
  const { sent, runs, handle, code } = await setup();
  const group = from('120@g.us', '62822');

  assert.equal(await handle(group, colleague, 'restart bot alert dong'), true);
  assert.deepEqual(runs, []);
  assert.deepEqual(sent.map(([chat]) => chat), ['62811@c.us', '120@g.us']);

  // Not from a colleague, and not from the owner inside a group.
  await handle(group, colleague, `approve ${code()}`);
  await handle(from('120@g.us', '62811'), owner, `approve ${code()}`);
  assert.deepEqual(runs, []);

  await handle(ownerChat, owner, `approve ${code()}`);
  await handle(ownerChat, owner, `approve ${code()}`);

  assert.deepEqual(runs, [code()]);
  assert.ok(sent.some(([chat, text]) => chat === '120@g.us' && /menyala lagi/.test(text)));
  assert.match(sent.at(-1)![1], /tidak ditemukan/);
});

test('a rejected restart never runs', async () => {
  const { sent, runs, handle, code } = await setup();

  await handle(ownerChat, owner, 'tolong restart alert');
  await handle(ownerChat, owner, `tolak ${code()} nanti saja`);
  await handle(ownerChat, owner, `approve ${code()}`);

  assert.deepEqual(runs, []);
  assert.ok(sent.some(([, text]) => /dibatalkan.*nanti saja/s.test(text)));
});

test('ordinary questions are left to the AI', async () => {
  const { sent, handle } = await setup();

  for (const text of ['kenapa bot alert restart terus?', 'cek bot alert', 'ok sip']) {
    assert.equal(await handle(ownerChat, owner, text), false, text);
  }
  assert.deepEqual(sent, []);
});

test('the restart writes the request and succeeds when the bot reports a new start', async () => {
  const dir = await folder();
  const env = { ALERT_RESTART_FILE: path.join(dir, 'restart.json'), ALERT_STATUS_FILE: path.join(dir, 'status.json') };
  await writeFile(env.ALERT_STATUS_FILE, JSON.stringify({ startedAt: '2000-01-01T00:00:00Z', connected: true }));
  setTimeout(() => void writeFile(env.ALERT_STATUS_FILE, JSON.stringify({ startedAt: new Date().toISOString(), connected: true })), 60);

  const result = await restartAlertBot('AB7K', env, { timeoutMs: 3_000, pollMs: 20 });

  assert.equal(result.ok, true);
  assert.equal(JSON.parse(await readFile(env.ALERT_RESTART_FILE, 'utf8')).code, 'AB7K');
});

test('the restart reports failure when the bot does not come back, or nothing is configured', async () => {
  const dir = await folder();
  const env = { ALERT_RESTART_FILE: path.join(dir, 'restart.json'), ALERT_STATUS_FILE: path.join(dir, 'status.json') };
  await writeFile(env.ALERT_STATUS_FILE, JSON.stringify({ startedAt: '2000-01-01T00:00:00Z', connected: true }));

  const stuck = await restartAlertBot('AB7K', env, { timeoutMs: 100, pollMs: 20 });
  assert.equal(stuck.ok, false);
  assert.match(stuck.text, /belum/);
  assert.equal((await restartAlertBot('AB7K', {})).ok, false);
});
