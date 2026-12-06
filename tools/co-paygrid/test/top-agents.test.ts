import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { Runner } from '../src/report.ts';
import { topAgents } from '../src/top-agents.ts';

const now = new Date('2026-12-06T12:00:00Z');
const env = { DATA_SSH: 'ec2-user@10.0.0.1' };

const report = {
  periode_wib: '2026-12-06 s/d 2026-12-06',
  agen_urut_nominal: [
    { agen: 'NEMO', kode: 'AGN-NEMO', merchant: 5, jumlah: 5613, nominal: 'Rp 742.947.452' },
    { agen: 'NP Group', kode: 'AGN-702152', merchant: 4, jumlah: 4541, nominal: 'Rp 481.539.000' },
  ],
  agen_urut_jumlah: [
    { agen: 'NP Group', kode: 'AGN-702152', merchant: 4, jumlah: 4541, nominal: 'Rp 481.539.000' },
    { agen: 'NEMO', kode: 'AGN-NEMO', merchant: 5, jumlah: 5613, nominal: 'Rp 742.947.452' },
  ],
};

function recorder(output: string) {
  const calls: string[][] = [];
  const run: Runner = async (_file, args) => { calls.push(args); return output; };
  return { calls, run };
}

test('top agents come as the finished text, ordered by amount or by count as asked, today without dates', async () => {
  const { calls, run } = recorder(`REPORT:${JSON.stringify(report)}\n`);

  assert.equal(await topAgents('nominal', {}, env, now, run),
    'Agen teratas (2026-12-06 s/d 2026-12-06 WIB), urut nominal top-up sukses terbesar:\n1. NEMO (AGN-NEMO): 5613 transaksi, Rp 742.947.452, 5 merchant\n2. NP Group (AGN-702152): 4541 transaksi, Rp 481.539.000, 4 merchant');
  assert.match(await topAgents('jumlah', {}, env, now, run), /urut jumlah top-up sukses terbanyak:\n1\. NP Group/);

  const params = JSON.parse(Buffer.from(Buffer.from(calls[0].at(-1)!.match(/base64_decode\('([A-Za-z0-9+/=]+)'\)/)![1], 'base64').toString().match(/\$P = json_decode\(base64_decode\('([A-Za-z0-9+/=]+)'\)/)![1], 'base64').toString());
  assert.deepEqual(params, { from: '2026-12-06', to: '2026-12-06', merchant: '' });
});

test('top agents: no sales is said plainly, bad dates are refused, and an error text is passed on unchanged', async () => {
  const empty = recorder('REPORT:{"periode_wib":"x","agen_urut_nominal":[],"agen_urut_jumlah":[]}\n');
  assert.match(await topAgents('nominal', {}, env, now, empty.run), /Belum ada top-up sukses/);

  assert.match(await topAgents('nominal', { from: '2026-12-07', to: '2026-12-06' }, env, now, empty.run), /ditolak/);
  assert.match(await topAgents('nominal', {}, {}, now, empty.run), /belum disambungkan/);
  assert.match(await topAgents('nominal', {}, env, now, recorder('tidak ada baris').run), /gagal/);
});
