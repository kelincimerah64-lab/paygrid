import assert from 'node:assert/strict';
import { mkdtemp, mkdir, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { loadConfig } from '../src/config.ts';
import { investigateLlm } from '../src/llm.ts';

const member = { name: 'Farrel', role: 'pemilik' as const };

async function appFolder() {
  const dir = await mkdtemp(path.join(tmpdir(), 'co-paygrid-'));
  await mkdir(path.join(dir, 'app'));
  await writeFile(path.join(dir, 'app', 'Hello.php'), '<?php echo "halo dari kode";');
  return { llm: { baseUrl: 'http://100.67.41.27:11434/v1', apiKey: 'ollama', model: 'qwen-test' }, paygridDir: dir };
}

type Answer = { status?: number; message?: object; error?: Error };

/** A fake Ollama: one prepared answer per request; keeps the request bodies. */
function fakeLlm(...answers: Answer[]) {
  const requests: Array<{ url: string; headers: Record<string, string>; body: any; signal?: AbortSignal }> = [];
  const fetchFn = (async (url: string, init: { headers: Record<string, string>; body: string; signal?: AbortSignal }) => {
    requests.push({ url, headers: init.headers, body: JSON.parse(init.body), signal: init.signal });
    const { status = 200, message = {}, error } = answers[Math.min(requests.length, answers.length) - 1];
    if (error) throw error;
    return new Response(JSON.stringify({ choices: [{ message: { role: 'assistant', ...message } }] }), { status });
  }) as unknown as typeof fetch;
  return { requests, fetchFn };
}

const toolCall = (name: string, args: unknown, id = 'c1') => ({ id, type: 'function', function: { name, arguments: typeof args === 'string' ? args : JSON.stringify(args) } });

test('a tool call is run on the app folder and its result goes back to the model', async () => {
  const call = toolCall('read_code', { path: 'app/Hello.php' });
  const { requests, fetchFn } = fakeLlm({ message: { content: '', tool_calls: [call] } }, { message: { content: '<think>hm</think>Isinya halo.' } });

  const reply = await investigateLlm(await appFolder(), member, 'cek Hello.php', fetchFn);

  assert.equal(reply.ok, true);
  assert.equal(reply.text, 'Isinya halo.');
  assert.equal(requests[0].url, 'http://100.67.41.27:11434/v1/chat/completions');
  assert.equal(requests[0].headers.Authorization, 'Bearer ollama');
  assert.equal(requests[0].body.model, 'qwen-test');
  assert.equal(requests[0].body.reasoning_effort, 'none');
  assert.equal(requests[0].body.stream, false);
  assert.ok(requests[0].signal, 'a timeout signal is set');
  assert.deepEqual(requests[0].body.tools.map((t: { function: { name: string } }) => t.function.name),
    ['read_code', 'search_code', 'get_logs', 'get_bot_status', 'get_alert_bot_status', 'check_health', 'get_paygrid_report', 'top_merchants', 'top_agents', 'agent_fee', 'check_merchant_withdrawals', 'find_withdrawal_problems', 'find_transaction', 'propose_action']);
  assert.equal(requests[0].body.tools[0].type, 'function');
  // The model's own turn is echoed, then the tool result with the call id.
  const sent = requests[1].body.messages;
  assert.deepEqual(sent.at(-2).tool_calls, [call]);
  assert.equal(sent.at(-1).role, 'tool');
  assert.equal(sent.at(-1).tool_call_id, 'c1');
  assert.match(sent.at(-1).content, /halo dari kode/);
});

test('a proposal is returned, and bad tool calls are answered instead of crashing', async () => {
  const { requests, fetchFn } = fakeLlm(
    {
      message: {
        tool_calls: [
          toolCall('delete_everything', {}, 'a'),
          toolCall('read_code', { path: 5 }, 'b'),
          toolCall('read_code', '{not json', 'c'),
          toolCall('get_logs', {}, 'd'),
          toolCall('propose_action', { summary: 's', plan: 'p', risk: 'r' }, 'e'),
        ],
      },
    },
    { message: { content: 'Ada usulan.' } },
  );

  const reply = await investigateLlm(await appFolder(), member, 'perbaiki', fetchFn);

  assert.deepEqual(reply.proposal, { summary: 's', plan: 'p', risk: 'r' });
  const results = requests[1].body.messages.filter((m: any) => m.role === 'tool').map((m: any) => m.content);
  assert.match(results[0], /Unknown tool/);
  assert.match(results[1], /Invalid arguments/);
  assert.match(results[2], /not valid JSON/);
  // The temporary folder has no log file.
  assert.match(results[3], /Tool failed/);
});

test('an unreachable Mac mini gives the fallback message, and a timeout does too', async () => {
  const down = fakeLlm({ error: new TypeError('fetch failed') });
  const slow = fakeLlm({ error: Object.assign(new Error('The operation was aborted due to timeout'), { name: 'TimeoutError' }) });

  for (const { fetchFn } of [down, slow]) {
    const reply = await investigateLlm(await appFolder(), member, 'halo', fetchFn);
    assert.equal(reply.ok, false);
    assert.match(reply.text, /AI lokal sedang tidak bisa dihubungi/);
  }
});

test('the model is told it reads a laptop copy only in a local test', async () => {
  const folder = await appFolder();
  const server = fakeLlm({ message: { content: 'ok' } });
  const laptop = fakeLlm({ message: { content: 'ok' } });

  await investigateLlm(folder, member, 'halo', server.fetchFn);
  await investigateLlm({ ...folder, localTest: true }, member, 'halo', laptop.fetchFn);

  const prompt = (body: any) => body.messages[0].content;
  assert.ok(!prompt(server.requests[0].body).includes('laptop'));
  assert.ok(prompt(laptop.requests[0].body).includes('laptop'));
  assert.match(prompt(server.requests[0].body), /tidak dijalankan/);
});

test('earlier turns of the chat are sent before the new question', async () => {
  const { requests, fetchFn } = fakeLlm({ message: { content: 'karena OFF' } });

  await investigateLlm({ ...(await appFolder()), history: [{ question: 'top up CM jalan?', answer: 'Tidak.' }] }, member, 'kenapa?', fetchFn);

  const messages = requests[0].body.messages;
  assert.deepEqual(messages.slice(1, 3), [
    { role: 'user', content: 'top up CM jalan?' },
    { role: 'assistant', content: 'Tidak.' },
  ]);
  assert.match(messages[3].content, /kenapa\?/);
});

test('an overloaded server is retried, a missing model is said plainly', async () => {
  const retried = fakeLlm({ status: 503 }, { message: { content: 'Siap.' } });
  const reply = await investigateLlm(await appFolder(), member, 'halo', retried.fetchFn, 1);
  assert.equal(retried.requests.length, 2);
  assert.equal(reply.text, 'Siap.');

  const missing = fakeLlm({ status: 404 });
  const notFound = await investigateLlm(await appFolder(), member, 'halo', missing.fetchFn);
  assert.equal(notFound.ok, false);
  assert.match(notFound.text, /model AI lokal tidak ditemukan/);
});

test('a model that never stops calling tools is cut off, and so is one that is too slow overall', async () => {
  const loop = fakeLlm({ message: { tool_calls: [toolCall('search_code', { pattern: 'halo' })] } });
  const cut = await investigateLlm(await appFolder(), member, 'cari', loop.fetchFn);
  assert.equal(loop.requests.length, 10);
  assert.equal(cut.ok, false);

  const never = fakeLlm({ message: { content: 'tidak dipakai' } });
  const late = await investigateLlm({ ...(await appFolder()), deadlineMs: 0 }, member, 'cari', never.fetchFn);
  assert.equal(never.requests.length, 0);
  assert.match(late.text, /terlalu lama/);
});

test('the top merchants list is sent as the answer as it is, without another round with the model', async () => {
  const keep = { ...process.env };
  const report = { periode_wib: '2026-12-06 s/d 2026-12-06', merchant_volume_tertinggi: [{ merchant: 'A', jumlah: 842, nominal: 'Rp 286.443.982' }], merchant_transaksi_terbanyak: [{ merchant: 'B', jumlah: 1840, nominal: 'Rp 248.144.000' }] };
  const folder = await appFolder();
  // "php artisan tinker ..." becomes "node artisan tinker ...": a file that prints the report line.
  await writeFile(path.join(folder.paygridDir, 'artisan'), `console.log('REPORT:' + ${JSON.stringify(JSON.stringify(report))});\n`);
  try {
    Object.assign(process.env, { DATA_LOCAL: 'true', PHP_BIN: process.execPath, PAYGRID_DIR: folder.paygridDir });
    const { requests, fetchFn } = fakeLlm({ message: { tool_calls: [toolCall('top_merchants', { by: 'jumlah' })] } }, { message: { content: 'dipakai kalau salah' } });

    const reply = await investigateLlm(folder, member, 'toko terbanyak hari ini', fetchFn);

    assert.equal(requests.length, 1);
    assert.equal(reply.ok, true);
    assert.equal(reply.text, 'Merchant teratas (2026-12-06 s/d 2026-12-06 WIB), urut jumlah top-up sukses terbanyak:\n1. B: 1840 transaksi, Rp 248.144.000');
  } finally {
    for (const key of ['DATA_LOCAL', 'PHP_BIN', 'PAYGRID_DIR']) key in keep ? (process.env[key] = keep[key]) : delete process.env[key];
  }
});

test('pictures go to the model with the question as data URIs, and a question without them stays plain text', async () => {
  const withPicture = fakeLlm({ message: { content: 'Itu dashboard.' } });
  await investigateLlm({ ...(await appFolder()), images: [{ mimetype: 'image/png', data: Buffer.from('abc') }] }, member, 'ini apa?', withPicture.fetchFn);

  const last = withPicture.requests[0].body.messages.at(-1);
  assert.equal(last.role, 'user');
  assert.equal(last.content[0].type, 'text');
  assert.match(last.content[0].text, /ini apa\?/);
  assert.deepEqual(last.content[1], { type: 'image_url', image_url: { url: 'data:image/png;base64,YWJj' } });

  const plain = fakeLlm({ message: { content: 'Halo.' } });
  await investigateLlm(await appFolder(), member, 'halo', plain.fetchFn);
  assert.equal(typeof plain.requests[0].body.messages.at(-1).content, 'string');
});

test('an answer that stops at a colon is sent back once to be finished', async () => {
  const { requests, fetchFn } = fakeLlm(
    { message: { content: 'Berikut ringkasan kondisi live PayGrid hari ini (06-Des-2026 WIB):' } },
    { message: { content: 'Toko terbanyak: ABC, 120 transaksi.' } },
  );

  const reply = await investigateLlm(await appFolder(), member, 'toko terbanyak hari ini', fetchFn);

  assert.equal(reply.text, 'Toko terbanyak: ABC, 120 transaksi.');
  assert.equal(requests.length, 2);
  assert.match(requests[1].body.messages.at(-1).content, /berhenti sebelum isinya/);
});

test('a model that keeps ending on a colon is asked only once', async () => {
  const { requests, fetchFn } = fakeLlm({ message: { content: 'Berikut datanya:' } });

  const reply = await investigateLlm(await appFolder(), member, 'data', fetchFn);

  assert.equal(requests.length, 2);
  assert.equal(reply.text, 'Berikut datanya:');
});

test('the server comes from the environment, and a blank base URL switches it off', () => {
  const keep = { ...process.env };
  try {
    Object.assign(process.env, { PAYGRID_DIR: '.', WAHA_URL: 'http://w', WAHA_API_KEY: 'k' });
    delete process.env.LLM_BASE_URL;
    assert.equal(loadConfig().llm, null);

    Object.assign(process.env, { LLM_BASE_URL: 'http://100.67.41.27:11434/v1/', LLM_API_KEY: 'ollama', LLM_MODEL: 'qwen3.5:9b' });
    assert.deepEqual(loadConfig().llm, { baseUrl: 'http://100.67.41.27:11434/v1', apiKey: 'ollama', model: 'qwen3.5:9b' });

    delete process.env.LLM_MODEL;
    assert.throws(() => loadConfig(), /LLM_MODEL/);
    process.env.LLM_MODEL = 'qwen3.5:9b';

    // The summary may use its own model.
    Object.assign(process.env, { DIGEST_TO: '6281', DIGEST_TIME: '18:00' });
    assert.equal(loadConfig().digest?.llm, null);
    Object.assign(process.env, { DIGEST_LLM_BASE_URL: 'http://big/v1/', DIGEST_LLM_API_KEY: 'k', DIGEST_LLM_MODEL: 'big' });
    assert.deepEqual(loadConfig().digest?.llm, { baseUrl: 'http://big/v1', apiKey: 'k', model: 'big' });
  } finally {
    for (const key of Object.keys(process.env)) if (!(key in keep)) delete process.env[key];
    Object.assign(process.env, keep);
  }
});
