import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { Runner } from '../src/report.ts';
import { withdrawalCheck, withdrawalProblems } from '../src/withdrawals.ts';

const now = new Date('2026-11-27T10:00:00Z');
const env = { DATA_SSH: 'ec2-user@10.0.0.1' };

function recorder() {
  const calls: string[][] = [];
  const run: Runner = async (_file, args) => {
    calls.push(args);
    return 'REPORT:{"merchant":"X"}';
  };
  const script = () => Buffer.from(calls[0].at(-1)!.match(/base64_decode\('([A-Za-z0-9+/=]+)'\)/)![1], 'base64').toString();
  const params = () => JSON.parse(Buffer.from(script().match(/\$P = json_decode\(base64_decode\('([A-Za-z0-9+/=]+)'\)/)![1], 'base64').toString());
  return { calls, run, script, params };
}

test('without dates the last seven days are checked, with the fixed withdrawal script', async () => {
  const { run, script, params } = recorder();

  assert.equal(await withdrawalCheck({ merchant: ' ligaprofit ' }, env, now, run), '{"merchant":"X"}');
  assert.deepEqual(params(), { from: '2026-11-21', to: '2026-11-27', merchant: 'ligaprofit' });
  assert.match(script(), /merchant_withdrawals/);
});

test('a merchant is required, and bad input never reaches the server', async () => {
  const { calls, run } = recorder();
  for (const input of [{}, { merchant: '  ' }, { merchant: "a'); DB::table('users')->delete(); //" }, { merchant: 'ok', from: '2026-01-01', to: '2026-11-27' }]) {
    assert.match(await withdrawalCheck(input as { merchant: string }, env, now, run), /ditolak/, JSON.stringify(input));
  }
  assert.equal(calls.length, 0);
});

test('the problem scan covers yesterday and today for all merchants, without account numbers', async () => {
  const { run, script, params } = recorder();

  await withdrawalProblems({}, env, now, run);

  assert.deepEqual(params(), { from: '2026-11-26', to: '2026-11-27', merchant: '' });
  assert.match(script(), /masih_pending_lama/);
  assert.ok(!script().includes('account_name'));
  assert.ok(!/'rekening'\s*=>/.test(script()));
});

test('the script never puts account numbers or owner names in its output', async () => {
  const { run, script } = recorder();
  await withdrawalCheck({ merchant: 'x1' }, env, now, run);

  const body = script();
  assert.ok(!body.includes('account_name'));
  // Account numbers are only used to count destinations.
  for (const line of body.split('\n').filter((l) => l.includes('account_number'))) {
    assert.ok(!/'[a-z_]+'\s*=>\s*\$[a-z]+(->|\[')account_number/i.test(line), line);
  }
});
