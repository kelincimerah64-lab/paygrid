import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { Runner } from '../src/report.ts';
import { findTransaction } from '../src/transaction.ts';

const env = { DATA_SSH: 'ec2-user@10.0.0.1' };

function recorder() {
  const calls: string[][] = [];
  const run: Runner = async (_file, args) => {
    calls.push(args);
    return 'REPORT:{"ditemukan":0}';
  };
  const script = () => Buffer.from(calls.at(-1)!.at(-1)!.match(/base64_decode\('([A-Za-z0-9+/=]+)'\)/)![1], 'base64').toString();
  const params = () => JSON.parse(Buffer.from(script().match(/\$P = json_decode\(base64_decode\('([A-Za-z0-9+/=]+)'\)/)![1], 'base64').toString());
  return { calls, run, script, params };
}

test('an id is looked up as pasted from a chat, without the trailing dots or backticks', async () => {
  const { run, params } = recorder();

  assert.equal(await findTransaction({ id: ' `1a725122-…` ' }, env, run), '{"ditemukan":0}');
  assert.deepEqual(params(), { id: '1a725122-' });
  await findTransaction({ id: 'WD-3cff617ad9834a5c...' }, env, run);
  assert.deepEqual(params(), { id: 'WD-3cff617ad9834a5c' });
});

test('short or odd ids are refused before anything runs', async () => {
  const { calls, run } = recorder();
  for (const id of ['', '12345', "abc123' OR 1=1", 'abc%%%%%%', 'x'.repeat(90)]) {
    assert.match(await findTransaction({ id }, env, run), /ditolak/, id);
  }
  assert.equal(calls.length, 0);
});

test('the script never outputs accounts, owners, customers or tokens', async () => {
  const { run, script } = recorder();
  await findTransaction({ id: 'abcdef123456' }, env, run);

  const body = script();
  for (const column of ['account_number', 'account_name', 'customer_reference', 'public_token', 'qr_string', 'payment_url']) {
    assert.ok(!body.includes(column), column);
  }
});
