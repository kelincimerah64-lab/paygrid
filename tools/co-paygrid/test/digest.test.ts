import assert from 'node:assert/strict';
import { test } from 'node:test';
import { dailyDigest, digestPrompt } from '../src/digest.ts';

const group = (title: string, texts: string[]) => ({
  title, messages: texts.map((text, i) => ({ time: `10:0${i}`, name: 'Andi', text, has_photo: text === 'bukti' })),
});

const settings = { paygrid: { url: 'https://pg.test', token: 't' }, llm: { baseUrl: 'http://llm.test/v1', apiKey: 'k', model: 'm' } };

test('the prompt lists each group with its messages and marks photos', () => {
  const prompt = digestPrompt([group('Toko A', ['saldo belum masuk', 'bukti']), group('Kosong', [])])!;

  assert.match(prompt, /### Toko A \(2 pesan\)/);
  assert.match(prompt, /10:00 Andi: saldo belum masuk/);
  assert.match(prompt, /10:01 Andi: bukti \[foto\]/);
  assert.doesNotMatch(prompt, /Kosong/);
  assert.equal(digestPrompt([group('Kosong', [])]), null);
});

test('a picture shows what the AI read from it, or just [foto] while that is not ready', () => {
  const prompt = digestPrompt([{ title: 'Toko A', messages: [
    { time: '10:00', name: 'Andi', text: 'bukti', has_photo: true, image_text: 'Transfer berhasil Rp 1.500.000' },
    { time: '10:01', name: 'Andi', text: '', has_photo: true, image_text: null },
  ] }])!;

  assert.match(prompt, /10:00 Andi: bukti \[foto: Transfer berhasil Rp 1\.500\.000\]/);
  assert.match(prompt, /10:01 Andi: \[foto\]/);
});

test('a sender from our own team is tagged [TIM], a merchant is not', () => {
  const prompt = digestPrompt([{ title: 'Toko A', messages: [
    { time: '10:00', name: 'Budi', text: 'saldo belum masuk', has_photo: false, team: false },
    { time: '10:01', name: 'Gummy', text: 'kami cek', has_photo: false, team: true },
  ] }])!;

  assert.match(prompt, /10:00 Budi: saldo belum masuk/);
  assert.match(prompt, /10:01 Gummy \[TIM\]: kami cek/);
});

test('a busy group keeps only its newest messages that fit', () => {
  const texts = Array.from({ length: 500 }, (_, i) => `pesan nomor ${i} ${'x'.repeat(100)}`);

  const prompt = digestPrompt([group('Ramai', texts)])!;

  assert.match(prompt, /terbaru ditampilkan/);
  assert.match(prompt, /pesan nomor 499/);
  assert.doesNotMatch(prompt, /pesan nomor 0 /);
});

test('the summary is the model answer without its thinking; an empty day says so without asking the model', async () => {
  const calls: string[] = [];
  const fetchFn = (async (url: string) => {
    calls.push(url);
    if (url.includes('chat-digest')) return Response.json({ groups: [group('Toko A', ['komplain settlement'])] });
    return Response.json({ choices: [{ message: { content: '<think>hmm</think>*Toko A*: komplain settlement' } }] });
  }) as unknown as typeof fetch;

  const text = await dailyDigest(settings, fetchFn);

  assert.match(text, /Ringkasan grup 24 jam terakhir/);
  assert.match(text, /\*Toko A\*: komplain settlement/);
  assert.doesNotMatch(text, /hmm/);

  const empty = (async () => Response.json({ groups: [] })) as unknown as typeof fetch;
  assert.match(await dailyDigest(settings, empty), /tidak ada obrolan/);
});

test('a failing website or model throws, so nothing is sent', async () => {
  const down = (async () => new Response('', { status: 500 })) as unknown as typeof fetch;
  await assert.rejects(dailyDigest(settings, down), /chat-digest answered 500/);

  const llmDown = (async (url: string) => (url.includes('chat-digest') ? Response.json({ groups: [group('A', ['x'])] }) : new Response('', { status: 503 }))) as unknown as typeof fetch;
  await assert.rejects(dailyDigest(settings, llmDown), /AI answered 503/);
});
