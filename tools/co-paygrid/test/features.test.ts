import assert from 'node:assert/strict';
import { mkdtemp } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import type { Member } from '../src/config.ts';
import { createFeatureRequests, FeatureStore } from '../src/features.ts';
import type { IncomingMessage } from '../src/whatsapp.ts';

const owner: Member = { name: 'Farrel', role: 'pemilik' };
const colleague: Member = { name: 'Edo', role: 'atasan' };
const from = (chat: string, sender: string): IncomingMessage =>
  ({ id: '1', chat, sender, fromMe: false, text: '', mentions: [], quotedAuthor: [] });
const ownerChat = from('62811@c.us', '62811');
const group = from('120@g.us', '62822');

async function setup(draft: (text: string) => Promise<string> = async () => 'Sudah ada: belum.') {
  const sent: Array<[string, string]> = [];
  const store = new FeatureStore(path.join(await mkdtemp(path.join(tmpdir(), 'features-')), 'features.json'));
  const handle = createFeatureRequests({ store, owners: ['62811'], send: async (chat, text) => { sent.push([chat, text]); }, draft });
  const code = () => sent.map(([, text]) => text.match(/REQ-[A-Z0-9]{4}/)?.[0]).find(Boolean)!;
  const textsTo = (chat: string) => sent.filter(([to]) => to === chat).map(([, text]) => text);
  return { sent, store, handle, code, textsTo };
}

test('a request is recorded, confirmed at once, and sent to the owner with a draft', async () => {
  const { sent, store, handle, code, textsTo } = await setup();

  assert.equal(await handle(group, colleague, 'request fitur: filter withdrawal gagal per bank'), true);

  const [saved] = await store.all();
  assert.deepEqual([saved.code, saved.text, saved.status, saved.requester.name, saved.chat],
    [code(), 'filter withdrawal gagal per bank', 'baru', 'Edo', '120@g.us']);
  // The requester hears first, before the draft is written.
  assert.equal(sent[0][0], '120@g.us');
  const toOwner = textsTo('62811@c.us')[0];
  assert.ok(toOwner.includes('filter withdrawal gagal per bank') && toOwner.includes('Sudah ada: belum.') && toOwner.includes(`terima ${code()}`));
});

test('the request is kept and still reaches the owner when the draft cannot be written', async () => {
  const { store, handle, textsTo } = await setup(async () => { throw new Error('kuota habis'); });

  await handle(group, colleague, 'Permintaan fitur  tombol export excel di halaman topup');

  assert.equal((await store.all()).length, 1);
  assert.match(textsTo('62811@c.us')[0], /Draf tidak bisa dibuat/);
});

test('only the owner decides, in private, and the requester is told', async () => {
  const { store, handle, code, textsTo } = await setup();
  await handle(group, colleague, 'request fitur: notifikasi saldo menipis');

  await handle(group, colleague, `terima ${code()}`);
  await handle(from('120@g.us', '62811'), owner, `terima ${code()}`);
  assert.equal((await store.all())[0].status, 'baru');

  await handle(ownerChat, owner, `terima ${code().toLowerCase()} minggu depan`);
  assert.deepEqual([(await store.all())[0].status, (await store.all())[0].note], ['diterima', 'minggu depan']);
  assert.ok(textsTo('120@g.us').some((text) => /diterima.*minggu depan/s.test(text)));

  await handle(ownerChat, owner, `selesai ${code()}`);
  assert.equal((await store.all())[0].status, 'selesai');

  // A finished request cannot be reopened by a late answer.
  await handle(ownerChat, owner, `tolak ${code()}`);
  assert.equal((await store.all())[0].status, 'selesai');
  assert.match(textsTo('62811@c.us').at(-1)!, /sudah selesai/);

  await handle(ownerChat, owner, 'terima REQ-ZZZZ');
  assert.match(textsTo('62811@c.us').at(-1)!, /tidak ditemukan/);
});

test('anyone can list the requests, and an empty one asks for the details', async () => {
  const { store, handle, textsTo } = await setup();
  await handle(group, colleague, 'daftar request');
  assert.match(textsTo('120@g.us').at(-1)!, /Belum ada/);

  await handle(group, colleague, 'request fitur');
  assert.match(textsTo('120@g.us').at(-1)!, /request fitur: /);
  assert.equal((await store.all()).length, 0);

  await handle(group, colleague, 'request fitur: laporan komisi bulanan');
  await handle(group, colleague, 'daftar permintaan fitur');
  assert.match(textsTo('120@g.us').at(-1)!, /REQ-[A-Z0-9]{4} \| baru \| Edo \| laporan komisi bulanan/);
});

test('ordinary messages and restart approvals are left alone', async () => {
  const { sent, handle } = await setup();

  for (const text of ['fitur topup itu gimana?', 'terima kasih ya', 'tolak AB7K', 'selesai', 'cek request topup yang pending']) {
    assert.equal(await handle(ownerChat, owner, text), false, text);
  }
  assert.deepEqual(sent, []);
});
