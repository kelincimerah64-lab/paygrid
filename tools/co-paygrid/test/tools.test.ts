import assert from 'node:assert/strict';
import { mkdtemp, mkdir, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { paygridToolList } from '../src/tools.ts';

test('without a filter, get_logs shows errors from the whole app, not only the Telegram bot', async () => {
  const dir = await mkdtemp(path.join(tmpdir(), 'co-paygrid-'));
  await mkdir(path.join(dir, 'storage', 'logs'), { recursive: true });
  await writeFile(path.join(dir, 'storage', 'logs', 'laravel.log'),
    '[t] local.ERROR: dashboard gagal\n[t] local.INFO: bottele jalan\n[t] local.ERROR: bottele gagal kirim\n');
  const getLogs = paygridToolList(dir).find((tool) => tool.name === 'get_logs')!;
  const read = async (args: object) => (await getLogs.handler(args as never, {})).content.map((c) => (c.type === 'text' ? c.text : '')).join('');

  const errors = await read({});
  assert.match(errors, /dashboard gagal/);
  assert.match(errors, /bottele gagal kirim/);
  assert.ok(!errors.includes('bottele jalan'));

  assert.ok(!(await read({ contains: 'bottele' })).includes('dashboard gagal'));
});
