import assert from 'node:assert/strict';
import { test } from 'node:test';
import { paygridReport, type Runner } from '../src/report.ts';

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
