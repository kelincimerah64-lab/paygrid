import assert from 'node:assert/strict';
import { test } from 'node:test';
import { agentFee, paygridReport, topMerchants, type Runner } from '../src/report.ts';

const now = new Date('2026-11-27T18:30:00Z'); // 28 Nov 01:30 WIB
const env = { DATA_SSH: 'ec2-user@10.0.0.1' };

function recorder(output = 'noise\nREPORT:{"periode":"x"}\n') {
  const calls: Array<{ file: string; args: string[]; cwd?: string }> = [];
  const run: Runner = async (file, args, cwd) => {
    calls.push({ file, args, cwd });
    return output;
  };
  /** The parameters the script received. */
  const params = () => {
    const outer = Buffer.from(calls[0].args.at(-1)!.match(/base64_decode\('([A-Za-z0-9+/=]+)'\)/)![1], 'base64').toString();
    return JSON.parse(Buffer.from(outer.match(/\$P = json_decode\(base64_decode\('([A-Za-z0-9+/=]+)'\)/)![1], 'base64').toString());
  };
  return { calls, run, params };
}

test('without dates the report covers today in WIB, over ssh, and only the report line is returned', async () => {
  const { calls, run, params } = recorder();

  const result = await paygridReport({}, env, now, run);

  assert.equal(result, '{"periode":"x"}');
  assert.equal(calls[0].file, 'ssh');
  assert.ok(calls[0].args.includes('ec2-user@10.0.0.1'));
  assert.deepEqual(params(), { from: '2026-11-28', to: '2026-11-28', merchant: '' });
});

test('both top merchant rankings are also written as ready-to-copy lines, first, each in its own order', async () => {
  const A = { merchant: 'A', jumlah: 842, nominal: 'Rp 286.443.982' };
  const B = { merchant: 'B', jumlah: 1840, nominal: 'Rp 248.144.000' };
  const report = { periode: 'x', merchant_volume_tertinggi: [A, B], merchant_transaksi_terbanyak: [B, A] };
  const { run } = recorder(`REPORT:${JSON.stringify(report)}\n`);

  const result = JSON.parse(await paygridReport({}, env, now, run));

  assert.deepEqual(Object.keys(result).slice(0, 2), ['merchant_urut_nominal_siap_tulis', 'merchant_urut_jumlah_transaksi_siap_tulis']);
  assert.equal(result.merchant_urut_nominal_siap_tulis, '1. A: 842 transaksi, Rp 286.443.982\n2. B: 1840 transaksi, Rp 248.144.000');
  assert.equal(result.merchant_urut_jumlah_transaksi_siap_tulis, '1. B: 1840 transaksi, Rp 248.144.000\n2. A: 842 transaksi, Rp 286.443.982');
  // The same rows are not repeated as raw arrays, and the rest of the report stays.
  assert.equal(result.merchant_volume_tertinggi, undefined);
  assert.equal(result.merchant_transaksi_terbanyak, undefined);
  assert.equal(result.periode, 'x');
});

test('top merchants come as the finished text, ordered by count or by amount as asked', async () => {
  const A = { merchant: 'A', jumlah: 842, nominal: 'Rp 286.443.982' };
  const B = { merchant: 'B', jumlah: 1840, nominal: 'Rp 248.144.000' };
  const report = { periode_wib: '2026-11-28 s/d 2026-11-28', merchant_volume_tertinggi: [A, B], merchant_transaksi_terbanyak: [B, A] };
  const { run } = recorder(`REPORT:${JSON.stringify(report)}\n`);

  assert.equal(await topMerchants('nominal', {}, env, now, run),
    'Merchant teratas (2026-11-28 s/d 2026-11-28 WIB), urut nominal top-up sukses terbesar:\n1. A: 842 transaksi, Rp 286.443.982\n2. B: 1840 transaksi, Rp 248.144.000');
  assert.equal(await topMerchants('jumlah', {}, env, now, run),
    'Merchant teratas (2026-11-28 s/d 2026-11-28 WIB), urut jumlah top-up sukses terbanyak:\n1. B: 1840 transaksi, Rp 248.144.000\n2. A: 842 transaksi, Rp 286.443.982');
});

test('top merchants: no sales is said plainly, and an error text is passed on unchanged', async () => {
  const empty = recorder('REPORT:{"periode_wib":"x","merchant_volume_tertinggi":[],"merchant_transaksi_terbanyak":[]}\n');
  assert.match(await topMerchants('jumlah', {}, env, now, empty.run), /Belum ada top-up sukses/);

  assert.match(await topMerchants('jumlah', { from: '2026-12-07', to: '2026-12-06' }, env, now, empty.run), /ditolak/);
  assert.match(await topMerchants('jumlah', {}, {}, now, empty.run), /belum disambungkan/);
});

test('an agent name reaches the script as encoded data, is checked, and is left out when empty', async () => {
  const { run, params } = recorder();
  await paygridReport({ from: '2026-11-01', to: '2026-11-30', agent: ' EPC ' }, env, now, run);
  assert.deepEqual(params(), { from: '2026-11-01', to: '2026-11-30', merchant: '', agent: 'EPC' });

  const bad = recorder();
  assert.match(await paygridReport({ agent: "x'; DROP TABLE agents;--" }, env, now, bad.run), /ditolak/);
  assert.equal(bad.calls.length, 0);

  const plain = recorder();
  await paygridReport({}, env, now, plain.run);
  assert.equal('agent' in plain.params(), false);
});

test('the fee of an agent comes as the finished text, and an unknown agent or an error is said plainly', async () => {
  const report = {
    periode_wib: '2026-11-01 s/d 2026-11-30', merchant: { jumlah: 15 },
    topup_per_status: [{ status: 'pending', jumlah: 14, nominal: 'Rp 6.720.009' }, { status: 'success', jumlah: 12732, nominal: 'Rp 2.800.381.824' }],
    withdrawal_per_status: [{ status: 'COMPLETED', jumlah: 156, nominal: 'Rp 3.365.683.097' }, { status: 'FAILED', jumlah: 10, nominal: 'Rp 221.864.000' }],
    total_fee: { topup_sukses: 'Rp 31.835.077', withdrawal_selesai: 'Rp 470.000' },
    fee_topup_sukses_per_merchant: [{ merchant: 'Agent 5758', fee: 'Rp 20.251.938' }, { merchant: 'KJ', fee: 'Rp 3.603.572' }],
    agen_cocok: [{ kode: 'AG-EPC', nama: 'EPC' }],
  };
  const { run } = recorder(`REPORT:${JSON.stringify(report)}\n`);

  assert.equal(await agentFee({ agent: 'EPC', from: '2026-11-01', to: '2026-11-30' }, env, now, run), [
    'Fee agen EPC (AG-EPC), 2026-11-01 s/d 2026-11-30 WIB, 15 merchant:',
    'Fee top-up sukses: Rp 31.835.077 (12732 transaksi, nominal Rp 2.800.381.824)',
    'Fee withdrawal selesai: Rp 470.000 (156 withdrawal, nominal Rp 3.365.683.097)',
    'Fee top-up per merchant:',
    '1. Agent 5758: Rp 20.251.938',
    '2. KJ: Rp 3.603.572',
  ].join('\n'));

  const two = recorder(`REPORT:${JSON.stringify({ ...report, agen_cocok: [{ kode: 'AG-EPC', nama: 'EPC' }, { kode: 'AG-EPD', nama: 'EPC 2' }] })}\n`);
  assert.match(await agentFee({ agent: 'EPC' }, env, now, two.run), /EPC \(AG-EPC\) \+ EPC 2 \(AG-EPD\).*\n[\s\S]*Catatan: 2 agen cocok/);

  const none = recorder('REPORT:{"periode_wib":"x","agen_cocok":[]}\n');
  assert.equal(await agentFee({ agent: ' Zzz ' }, env, now, none.run), 'Fee agen "Zzz": agen tidak ditemukan.');

  assert.match(await agentFee({ agent: "x'; DROP" }, env, now, none.run), /ditolak/);
  assert.match(await agentFee({ agent: 'EPC' }, {}, now, none.run), /belum disambungkan/);
});

test('a merchant name only reaches the server as encoded data', async () => {
  const { calls, run, params } = recorder();

  await paygridReport({ from: '2026-11-01', to: '2026-11-28', merchant: 'Agent 5758' }, env, now, run);

  assert.deepEqual(params(), { from: '2026-11-01', to: '2026-11-28', merchant: 'Agent 5758' });
  assert.ok(!calls[0].args.join(' ').includes('Agent 5758'));
});

test('bad dates, long ranges and odd names are refused before anything runs', async () => {
  const { calls, run } = recorder();
  for (const input of [
    { from: 'kemarin' }, { from: '2026-02-30' }, { from: '2026-11-28', to: '2026-11-01' },
    { from: '2026-01-01', to: '2026-11-28' }, { merchant: "x'; DROP TABLE users;--" },
  ]) {
    assert.match(await paygridReport(input, env, now, run), /ditolak/, JSON.stringify(input));
  }
  assert.equal(calls.length, 0);
});

test('on the server itself the app folder is used instead of ssh, and without either nothing runs', async () => {
  const local = recorder();
  await paygridReport({}, { DATA_LOCAL: 'true', PAYGRID_DIR: '/var/www/paygrid', PHP_BIN: 'php' }, now, local.run);
  assert.equal(local.calls[0].file, 'php');
  assert.equal(local.calls[0].cwd, '/var/www/paygrid');

  const none = recorder();
  assert.match(await paygridReport({}, {}, now, none.run), /belum/);
  assert.match(await paygridReport({}, { DATA_SSH: 'ec2-user@host; rm -rf /' }, now, none.run), /belum/);
  assert.equal(none.calls.length, 0);
});

test('a failed or empty run is reported without the command', async () => {
  const failing: Runner = async () => { throw new Error('Command failed: ssh ... base64_decode(\'abc\')'); };
  const answer = await paygridReport({}, env, now, failing);
  assert.match(answer, /gagal/);
  assert.ok(!answer.includes('base64'));

  assert.match(await paygridReport({}, env, now, recorder('tidak ada baris').run), /gagal/);
});
