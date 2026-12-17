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
    date: null,
    lines: [
      { account: 'Nobu E-wallet', amount: 4665659 },
      { account: 'Nobu OVB (Bi-Fast & RTOL)', amount: 151609939 },
      { account: 'Durpay', amount: 70608 },
      { account: 'Artageto', amount: 13756680 },
      { account: 'Magneto HG-Amin', amount: 9440199 },
    ],
    services: [],
    remarks: '',
    pic: '',
  });
});

test('the grouped "Inacash / Billway" report reads every balance, a service whose name has a colon, and a lowercase "pic :" tagged with a mention', () => {
  const report = parseBalanceReport(`DAILY BALANCE & SERVICE MONITORING

Update Pukul: 16.00
Tanggal:09/12/2026

1. Balance Monitoring (Inacash)
•Nobu E-wallet: Rp 11.038.442.645
•Kitatrust : 41.051.575.201

1. Balance Monitoring (Billway)
•HG Disburse: Rp 136,500,800,051

1. Service Cash in & Cash Out (Inacash)
•WD Jalur Nobu (inacash): BIFAST, RTOL, Ewallet : AMAN
•QRIS Nobu : AMAN

1. Service Cash in & Cash Out (Billway)
•QRIS Nobu: AMAN

pic : @\u2068CS INA Gordon\u2069
`)!;

  assert.deepEqual(report.lines, [
    { account: 'Nobu E-wallet', amount: 11038442645 },
    { account: 'Kitatrust', amount: 41051575201 },
    { account: 'HG Disburse', amount: 136500800051 },
  ]);
  assert.deepEqual(report.services, [
    { name: 'WD Jalur Nobu (inacash): BIFAST, RTOL, Ewallet', status: 'AMAN' },
    { name: 'QRIS Nobu (Inacash)', status: 'AMAN' },
    { name: 'QRIS Nobu (Billway)', status: 'AMAN' },
  ]);
  assert.equal(report.pic, '@CS INA Gordon');
});

test('other chat is not a report: no header, or a header without amounts', () => {
  assert.equal(parseBalanceReport('Saldo Durpay : Rp 5.000'), null);
  assert.equal(parseBalanceReport('Berikut update saldo saat ini pukul 14.14: belum ada'), null);
  assert.equal(parseBalanceReport('halo semua'), null);
  // A typo in the header, and a different set of accounts, still read.
  assert.deepEqual(parseBalanceReport('Berikut update saldo saat ini puku 9.05:\n*TGP* :Rp 23.238.527'), { time: '09:05', date: null, lines: [{ account: 'TGP', amount: 23238527 }], services: [], remarks: '', pic: '' });
});

test('the "Daily Balance & Service Monitoring" format reads balances, service status, remarks and the PIC', () => {
  const daily = `DAILY BALANCE & SERVICE MONITORING

Update Pukul: [12:05 WIB]
Tanggal: [10/12/2026]

1. Balance Monitoring
•  Nobu E-wallet: Rp 4.243.009.
•  Nobu OVB (BI-FAST & RTOL): Rp 30.767.986.
•  Magneto HG-Amin: Rp 8.305.947.3
•  Kitatrust: Rp5.260.984.

2. Service Status Monitoring

•  WD Jalur INA: AMAN
•  QRIS Nobu: AMAN

3. Remarks / Notes**

- Layanan disbursement ke rekening **OVO mengalami gangguan** akibat   kendala dari pihak bank.

PIC CS:
[Resa Wijaya]`;
  assert.deepEqual(parseBalanceReport(daily), {
    time: '12:05',
    date: '2026-12-10',
    lines: [
      { account: 'Nobu E-wallet', amount: 4243009 },
      { account: 'Nobu OVB (BI-FAST & RTOL)', amount: 30767986 },
      { account: 'Magneto HG-Amin', amount: 8305947 },
      { account: 'Kitatrust', amount: 5260984 },
    ],
    services: [{ name: 'WD Jalur INA', status: 'AMAN' }, { name: 'QRIS Nobu', status: 'AMAN' }],
    remarks: 'Layanan disbursement ke rekening OVO mengalami gangguan akibat kendala dari pihak bank.',
    pic: 'Resa Wijaya',
  });
  assert.equal(parseBalanceReport('Update Pukul: [10:05 WIB]\n•  TGP: Rp 1.000\nPIC CS: [Resa Wijaya]')?.pic, 'Resa Wijaya');
});

test('the official format: same "1." on every heading, [AMAN ] brackets, an empty remark and two CS under PIC', () => {
  const official = `@Farrel di ikut format ini
DAILY BALANCE & SERVICE MONITORING

*Update Pukul: 20.05
*Tanggal:09/12/2026

1. Balance Monitoring
•  Nobu E-wallet:Rp 4.833.581.748
•  Nobu OVB (BI-FAST & RTOL):Rp 44.819.658.881
•  Durpay:IDR 97.920.305.129
•  Kitatrust:Rp 36.590.498.192

1. Service Status Monitoring

•  WD Jalur INA: [AMAN]
•  QRIS Inacash: [AMAN ]

1. Remarks / Notes
•  -

PIC CS: @CS INA Gordon
CS - Naela`;
  assert.deepEqual(parseBalanceReport(official), {
    time: '20:05',
    date: '2026-12-09',
    lines: [
      { account: 'Nobu E-wallet', amount: 4833581748 },
      { account: 'Nobu OVB (BI-FAST & RTOL)', amount: 44819658881 },
      { account: 'Durpay', amount: 97920305129 },
      { account: 'Kitatrust', amount: 36590498192 },
    ],
    services: [{ name: 'WD Jalur INA', status: 'AMAN' }, { name: 'QRIS Inacash', status: 'AMAN' }],
    remarks: '',
    pic: '@CS INA Gordon / CS - Naela',
  });
});

test('as WhatsApp really delivers it: invisible word joiners (U+2060) around the spaces change nothing', () => {
  const joined = 'DAILY BALANCE & SERVICE MONITORING\n\n*Update Pukul: 16.20\n*Tanggal:10/12/2026\n\n1.\u2060 \u2060Balance Monitoring\n•\u2060  \u2060Nobu E-wallet:Rp 1.000.000\n•\u2060  \u2060Durpay:IDR 2.000.000\n\n1.\u2060 \u2060Service Status Monitoring\n\n•\u2060  \u2060WD Jalur INA: [AMAN]\n•\u2060  \u2060QRIS Inacash: [AMAN ]\n\n1.\u2060 \u2060Remarks / Notes\n•\u2060  \u2060-\n\nPIC CS: @271154891739329\nCS - Naela';
  const report = parseBalanceReport(joined)!;

  assert.deepEqual(report.lines.map((line) => line.account), ['Nobu E-wallet', 'Durpay']);
  assert.deepEqual(report.services, [{ name: 'WD Jalur INA', status: 'AMAN' }, { name: 'QRIS Inacash', status: 'AMAN' }]);
  assert.equal(report.remarks, '');
  assert.equal(report.pic, '@271154891739329 / CS - Naela');
  assert.equal(report.date, '2026-12-10');
});

test('a report is posted to PayGrid with the day it was sent, the time written in it, and who sent it', async () => {
  const calls: Array<{ url: string; auth: string; body: Record<string, unknown> }> = [];
  const fetchFn = (async (url: string, init: { headers: Record<string, string>; body: string }) => {
    calls.push({ url, auth: init.headers.Authorization, body: JSON.parse(init.body) });
    return new Response('{}');
  }) as unknown as typeof fetch;

  assert.equal(await recordBalance(message(REPORT), { groupIds: ['120@g.us'], url: 'https://pay.test', token: 't0k' }, fetchFn), true);
  assert.equal(await recordBalance(message('halo'), { groupIds: ['120@g.us'], url: 'https://pay.test', token: 't0k' }, fetchFn), false);

  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, 'https://pay.test/api/saldo-reports');
  assert.equal(calls[0].auth, 'Bearer t0k');
  assert.equal(calls[0].body.reported_at, '2026-12-09T14:14:00+07:00');
  assert.equal(calls[0].body.reporter_name, 'Michael Learns');
  assert.equal(calls[0].body.message_id, 'false_120@g.us_ABC_1@lid');
});

test('the "Tanggal" in the report is the date, unless it is more than a day from when it was sent', async () => {
  const sent: string[] = [];
  const fetchFn = (async (_url: string, init: { body: string }) => {
    sent.push(JSON.parse(init.body).reported_at);
    return new Response('{}');
  }) as unknown as typeof fetch;
  const saldo = { groupIds: ['120@g.us'], url: 'https://pay.test', token: 't' };
  const withDate = (date: string) => message(`Update Pukul: 23.55\nTanggal: ${date}\n•  TGP: Rp 1.000`);

  // Sent on 9 Dec (Jakarta): the 9th and the 10th are taken as written, a typo year or a 13th month fall back to the sent day.
  for (const date of ['09/12/2026', '10/12/2026', '09/12/2025', '09/13/2026', '31/02/2026']) await recordBalance(withDate(date), saldo, fetchFn);
  assert.deepEqual(sent, ['2026-12-09T23:55:00+07:00', '2026-12-10T23:55:00+07:00', '2026-12-09T23:55:00+07:00', '2026-12-09T23:55:00+07:00', '2026-12-09T23:55:00+07:00']);
});

test('a refusal from PayGrid is an error, so it is logged and not mistaken for success', async () => {
  const refused = (async () => new Response('no', { status: 401 })) as unknown as typeof fetch;

  await assert.rejects(recordBalance(message(REPORT), { groupIds: ['g'], url: 'https://pay.test', token: 'x' }, refused), /401/);
});
