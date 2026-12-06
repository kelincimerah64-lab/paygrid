import assert from 'node:assert/strict';
import { mkdtemp, mkdir, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { investigateGemini } from '../src/gemini.ts';

const member = { name: 'Farrel', role: 'pemilik' as const };

async function appFolder() {
  const dir = await mkdtemp(path.join(tmpdir(), 'co-paygrid-'));
  await mkdir(path.join(dir, 'app'));
  await writeFile(path.join(dir, 'app', 'Hello.php'), '<?php echo "halo dari kode";');
  return { gemini: { apiKey: 'g-key', model: 'gemini-test' }, paygridDir: dir };
}

/** A fake Gemini: one prepared answer per request; keeps the request bodies. */
function fakeGemini(...answers: Array<{ status?: number; parts?: object[] }>) {
  const requests: Array<{ url: string; headers: Record<string, string>; body: any }> = [];
  const fetchFn = (async (url: string, init: { headers: Record<string, string>; body: string }) => {
    requests.push({ url, headers: init.headers, body: JSON.parse(init.body) });
    const { status = 200, parts = [] } = answers[Math.min(requests.length, answers.length) - 1];
    return new Response(JSON.stringify({ candidates: [{ content: { role: 'model', parts } }] }), { status });
  }) as unknown as typeof fetch;
  return { requests, fetchFn };
}

test('a tool call is run on the app folder and its result goes back to the model', async () => {
  const call = { functionCall: { id: 'c1', name: 'read_code', args: { path: 'app/Hello.php' } }, thoughtSignature: 'sig' };
  const { requests, fetchFn } = fakeGemini({ parts: [call] }, { parts: [{ text: 'pikiran', thought: true }, { text: 'Isinya halo.' }] });

  const reply = await investigateGemini(await appFolder(), member, 'cek Hello.php', fetchFn);

  assert.equal(reply.ok, true);
  assert.equal(reply.text, 'Isinya halo.');
  assert.ok(requests[0].url.endsWith('/models/gemini-test:generateContent'));
  assert.equal(requests[0].headers['x-goog-api-key'], 'g-key');
  assert.ok(!requests[0].url.includes('g-key'));
  assert.deepEqual(requests[0].body.tools[0].functionDeclarations.map((f: { name: string }) => f.name),
    ['read_code', 'search_code', 'get_logs', 'get_bot_status', 'get_alert_bot_status', 'check_health', 'get_paygrid_report', 'top_merchants', 'top_agents', 'agent_fee', 'check_merchant_withdrawals', 'find_withdrawal_problems', 'find_transaction', 'propose_action']);
  // The model's own turn is echoed unchanged (Gemini needs its thought signature), then the tool result.
  assert.deepEqual(requests[1].body.contents[1].parts, [call]);
  const result = requests[1].body.contents[2].parts[0].functionResponse;
  assert.equal(result.id, 'c1');
  assert.match(result.response.result, /halo dari kode/);
});

test('a proposal is returned, and bad tool calls are answered instead of crashing', async () => {
  const { requests, fetchFn } = fakeGemini(
    {
      parts: [
        { functionCall: { name: 'delete_everything', args: {} } },
        { functionCall: { name: 'read_code', args: { path: 5 } } },
        { functionCall: { name: 'get_logs', args: {} } },
        { functionCall: { name: 'propose_action', args: { summary: 's', plan: 'p', risk: 'r' } } },
      ],
    },
    { parts: [{ text: 'Ada usulan.' }] },
  );

  const reply = await investigateGemini(await appFolder(), member, 'perbaiki', fetchFn);

  assert.deepEqual(reply.proposal, { summary: 's', plan: 'p', risk: 'r' });
  const results = requests[1].body.contents[2].parts.map((p: any) => p.functionResponse.response.result);
  assert.match(results[0], /Unknown tool/);
  assert.match(results[1], /Invalid arguments/);
  // The temporary folder has no log file.
  assert.match(results[2], /Tool failed/);
});

test('the model is told it reads a laptop copy only in a local test', async () => {
  const folder = await appFolder();
  const server = fakeGemini({ parts: [{ text: 'ok' }] });
  const laptop = fakeGemini({ parts: [{ text: 'ok' }] });

  await investigateGemini(folder, member, 'halo', server.fetchFn);
  await investigateGemini({ ...folder, localTest: true }, member, 'halo', laptop.fetchFn);

  const prompt = (body: any) => body.systemInstruction.parts[0].text;
  assert.ok(!prompt(server.requests[0].body).includes('laptop'));
  assert.ok(prompt(laptop.requests[0].body).includes('laptop'));
  // Proposals are never run, wherever the bot is.
  assert.match(prompt(server.requests[0].body), /tidak dijalankan/);
});

test('earlier turns of the chat are sent before the new question', async () => {
  const { requests, fetchFn } = fakeGemini({ parts: [{ text: 'karena OFF' }] });

  await investigateGemini({ ...(await appFolder()), history: [{ question: 'top up CM jalan?', answer: 'Tidak.' }] }, member, 'kenapa?', fetchFn);

  const contents = requests[0].body.contents;
  assert.deepEqual(contents.slice(0, 2), [
    { role: 'user', parts: [{ text: 'top up CM jalan?' }] },
    { role: 'model', parts: [{ text: 'Tidak.' }] },
  ]);
  assert.match(contents[2].parts[0].text, /kenapa\?/);
});

test('an exhausted quota is said plainly', async () => {
  const { fetchFn } = fakeGemini({ status: 429 });

  const reply = await investigateGemini(await appFolder(), member, 'halo', fetchFn);

  assert.equal(reply.ok, false);
  assert.match(reply.text, /kuota/i);
});

test('an overloaded model is retried', async () => {
  const { requests, fetchFn } = fakeGemini({ status: 503 }, { parts: [{ text: 'Siap.' }] });

  const reply = await investigateGemini(await appFolder(), member, 'halo', fetchFn, 1);

  assert.equal(requests.length, 2);
  assert.equal(reply.text, 'Siap.');
});

test('a model that never stops calling tools is cut off', async () => {
  const { requests, fetchFn } = fakeGemini({ parts: [{ functionCall: { name: 'search_code', args: { pattern: 'halo' } } }] });

  const reply = await investigateGemini(await appFolder(), member, 'cari', fetchFn);

  assert.equal(requests.length, 10);
  assert.equal(reply.ok, false);
});
