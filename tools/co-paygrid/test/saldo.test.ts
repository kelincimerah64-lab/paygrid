import assert from 'node:assert/strict';
import { test } from 'node:test';
import { parseAmount, parseBalanceReport, recordBalance } from '../src/saldo.ts';
import type { IncomingMessage } from '../src/whatsapp.ts';

// As WhatsApp delivers it: bold markers, tabs, mixed number styles.
const REPORT = `*Berikut update saldo saat ini pukul* 14.14:

•  *Nobu E-wallet*:Rp 4,665,659
•  *Nobu OVB (Bi-Fast & RTOL)* :Rp 151,609,939
•  *Durpay* :IDR 70.608
•  *Artageto* :\tRp 13.756.680
•  *Magneto HG-Amin* :Rp 9.440.199`;

const message = (text: string): IncomingMessage => ({
  id: 'false_120@g.us_ABC_1@lid', chat: '120@g.us', sender: '14846387918', senderName: 'Michael Learns',
  sentAt: Date.parse('2026-12-09T03:03:00Z') / 1000, fromMe: false, text, mentions: [], quotedAuthor: [],
});

test('amounts with comma or dot thousands, and with decimals, become whole rupiah', () => {
  assert.deepEqual(['4,665,659', '70.608', '82.671.873', '1.000,50', '9'].map(parseAmount), [4665659, 70608, 82671873, 1000, 9]);
});

test('a balance report gives its time and one amount per account, whatever the bullets and spacing', () => {
  assert.deepEqual(parseBalanceReport(REPORT), {
    time: '14:14',
    lines: [
      { account: 'Nobu E-wallet', amount: 4665659 },
      { account: 'Nobu OVB (Bi-Fast & RTOL)', amount: 151609939 },
      { account: 'Durpay', amount: 70608 },
      { account: 'Artageto', amount: 13756680 },
      { account: 'Magneto HG-Amin', amount: 9440199 },
    ],
  });
});

test('other chat is not a report: no header, or a header without amounts', () => {
  assert.equal(parseBalanceReport('Saldo Durpay : Rp 5.000'), null);
  assert.equal(parseBalanceReport('Berikut update saldo saat ini pukul 14.14: belum ada'), null);
  assert.equal(parseBalanceReport('halo semua'), null);
  // A typo in the header, and a different set of accounts, still read.
  assert.deepEqual(parseBalanceReport('Berikut update saldo saat ini puku 9.05:\n*TGP* :Rp 23.238.527'), { time: '09:05', lines: [{ account: 'TGP', amount: 23238527 }] });
});

test('a report is posted to PayGrid with the day it was sent, the time written in it, and who sent it', async () => {
  const calls: Array<{ url: string; auth: string; body: Record<string, unknown> }> = [];
  const fetchFn = (async (url: string, init: { headers: Record<string, string>; body: string }) => {
    calls.push({ url, auth: init.headers.Authorization, body: JSON.parse(init.body) });
    return new Response('{}');
  }) as unknown as typeof fetch;

  assert.equal(await recordBalance(message(REPORT), { groupId: '120@g.us', url: 'https://pay.test', token: 't0k' }, fetchFn), true);
  assert.equal(await recordBalance(message('halo'), { groupId: '120@g.us', url: 'https://pay.test', token: 't0k' }, fetchFn), false);

  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, 'https://pay.test/api/saldo-reports');
  assert.equal(calls[0].auth, 'Bearer t0k');
  assert.equal(calls[0].body.reported_at, '2026-12-09T14:14:00+07:00');
  assert.equal(calls[0].body.reporter_name, 'Michael Learns');
  assert.equal(calls[0].body.message_id, 'false_120@g.us_ABC_1@lid');
});

test('a refusal from PayGrid is an error, so it is logged and not mistaken for success', async () => {
  const refused = (async () => new Response('no', { status: 401 })) as unknown as typeof fetch;

  await assert.rejects(recordBalance(message(REPORT), { groupId: 'g', url: 'https://pay.test', token: 'x' }, refused), /401/);
});
