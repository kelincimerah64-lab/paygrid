import { z } from 'zod';
import { INVESTIGATE_PROMPT, type AgentReply } from './agent.ts';
import type { Turn } from './chat.ts';
import type { Config, Member } from './config.ts';
import { LOCAL_NOTE, PROPOSAL_NOTE } from './gemini.ts';
import { redact } from './guard.ts';
import { loadKnowledge } from './knowledge.ts';
import type { Proposal } from './requests.ts';
import { FINAL_ANSWER_TOOLS, paygridToolList } from './tools.ts';
import type { DownloadedImage } from './whatsapp.ts';

const MAX_TURNS = 10;
const RETRIES = 2;
// One round of the 9B model after a long report can take over a minute.
const REQUEST_TIMEOUT_MS = 120_000;
// All rounds of one question together, so ten slow rounds cannot keep a chat waiting for ten minutes.
const TOTAL_DEADLINE_MS = 180_000;

const UNREACHABLE = 'Maaf, AI lokal sedang tidak bisa dihubungi. Coba lagi nanti.';
const GENERIC = 'Maaf, saya gagal memproses ini. Farrel bisa cek log agent.';
const failed = (text: string): AgentReply => ({ text, ok: false });

// A 9B model drifts into English and invents file names unless told plainly.
const STYLE_NOTE = `## Gaya jawab
Jawab selalu dalam bahasa Indonesia, singkat. Jawab hanya dari hasil tool. Kalau belum cukup, panggil tool lagi atau bilang belum tahu.
Jangan mengarang nama file atau isi kode: cari dulu dengan search_code, lalu baca file yang ditemukan.
Kalau sebuah tool data gagal, sebut tool itu gagal dan berhenti. Jangan menyarankan langkah lain.
Jangan mengakhiri jawaban dengan titik dua. Tulis isinya langsung, misalnya nama dan angkanya.`;

// A small model sometimes stops after its opening line ("Berikut ringkasannya:") and never writes the content.
const CONTINUE = 'Jawabanmu berhenti sebelum isinya. Tulis isinya sekarang dari hasil tool di atas. Kalau datanya belum ada, panggil tool-nya dulu.';

type Tool = ReturnType<typeof paygridToolList>[number];
interface ToolCall { id?: string; function?: { name?: string; arguments?: string } }
type ContentPart = { type: 'text'; text: string } | { type: 'image_url'; image_url: { url: string } };
interface Message { role: 'system' | 'user' | 'assistant' | 'tool'; content: string | ContentPart[] | null; tool_calls?: ToolCall[]; tool_call_id?: string }

export interface LlmSettings {
  llm: NonNullable<Config['llm']>;
  paygridDir: string;
  /** True when the app folder is a developer copy, not the live server. */
  localTest?: boolean;
  /** Earlier turns of the same chat, oldest first. */
  history?: Turn[];
  /** Pictures that came with this question (the model reads them; they are not kept in the history). */
  images?: DownloadedImage[];
  deadlineMs?: number;
}

/** Runs one tool the model asked for. Every problem becomes text the model can react to. */
async function runTool(tools: Tool[], call: ToolCall): Promise<string> {
  const name = call.function?.name ?? '';
  const tool = tools.find((t) => t.name === name);
  if (!tool) return `Unknown tool: ${name}`;
  let raw: unknown;
  try {
    raw = JSON.parse(call.function?.arguments || '{}');
  } catch {
    return 'Invalid arguments: not valid JSON';
  }
  const args = z.object(tool.inputSchema).safeParse(raw);
  if (!args.success) return `Invalid arguments: ${args.error.message}`;
  console.log(`[llm] tool ${name} ${redact(JSON.stringify(args.data)).slice(0, 300)}`);
  try {
    const result = await tool.handler(args.data as never, {});
    return result.content.map((c) => (c.type === 'text' ? c.text : '')).join('\n');
  } catch (error) {
    return `Tool failed: ${redact((error as Error).message)}`;
  }
}

/** The question as text, or as text plus its pictures (data URIs, the form Ollama's OpenAI-compatible API reads). */
const userContent = (text: string, images: DownloadedImage[]): string | ContentPart[] =>
  images.length === 0
    ? text
    : [{ type: 'text', text }, ...images.map((image): ContentPart => ({ type: 'image_url', image_url: { url: `data:${image.mimetype};base64,${image.data.toString('base64')}` } }))];

/** Some reasoning models put their thinking in the answer between <think> tags. */
const stripThinking = (text: string) => text.replace(/<think>[\s\S]*?<\/think>/g, '').trim();

/** The same read-only investigation as the Gemini and Claude agents, on a self-hosted OpenAI-compatible server (Ollama). */
export async function investigateLlm(
  settings: LlmSettings, member: Member, message: string, fetchFn: typeof fetch = fetch, retryMs = 3000,
): Promise<AgentReply> {
  const { llm } = settings;
  const started = Date.now();
  let proposal: Proposal | undefined;
  const tools: Tool[] = paygridToolList(settings.paygridDir, (p) => { proposal ??= p; });
  const toolDefinitions = tools.map((t) => ({
    type: 'function', function: { name: t.name, description: t.description, parameters: z.toJSONSchema(z.object(t.inputSchema)) },
  }));
  const messages: Message[] = [
    {
      role: 'system',
      content: [
        INVESTIGATE_PROMPT, PROPOSAL_NOTE, STYLE_NOTE, ...(settings.localTest ? [LOCAL_NOTE] : []),
        ...[await loadKnowledge()].filter(Boolean),
        // So "kemarin" or "bulan ini" can be turned into dates.
        `Tanggal hari ini (WIB): ${new Date().toLocaleDateString('sv-SE', { timeZone: 'Asia/Jakarta' })}`,
      ].join('\n\n'),
    },
    ...(settings.history ?? []).flatMap((turn): Message[] => [
      { role: 'user', content: turn.question },
      { role: 'assistant', content: turn.answer },
    ]),
    { role: 'user', content: userContent(`Pengirim: ${member.name} (peran: ${member.role})\nPesan: ${message}`, settings.images ?? []) },
  ];

  const ask = async (): Promise<Response> => {
    for (let attempt = 0; ; attempt++) {
      const response = await fetchFn(`${llm.baseUrl}/chat/completions`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${llm.apiKey}` },
        // reasoning_effort "none": no thinking phase, so a small model answers in seconds.
        body: JSON.stringify({ model: llm.model, messages, tools: toolDefinitions, reasoning_effort: 'none', stream: false }),
        signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS),
      });
      if (![500, 503].includes(response.status) || attempt >= RETRIES) return response;
      await new Promise((resolve) => setTimeout(resolve, retryMs * (attempt + 1)));
    }
  };

  let nudged = false;
  try {
    for (let turn = 0; turn < MAX_TURNS; turn++) {
      if (Date.now() - started >= (settings.deadlineMs ?? TOTAL_DEADLINE_MS)) {
        return failed('Maaf, AI lokal terlalu lama menjawab. Coba pertanyaan yang lebih sempit.');
      }
      const response = await ask();
      if (!response.ok) {
        console.error(`[llm] answered ${response.status}`, redact(await response.text()).slice(0, 500));
        return failed(response.status === 404 ? 'Maaf, model AI lokal tidak ditemukan di server AI.' : GENERIC);
      }
      const body = (await response.json()) as { choices?: Array<{ message?: { content?: string | null; tool_calls?: ToolCall[] } }> };
      const reply = body.choices?.[0]?.message;
      const calls = reply?.tool_calls ?? [];

      if (calls.length === 0) {
        const text = stripThinking(reply?.content ?? '');
        if (text.endsWith(':') && !nudged) {
          nudged = true;
          messages.push({ role: 'assistant', content: text }, { role: 'user', content: CONTINUE });
          continue;
        }
        return text ? { text: redact(text), ok: true, proposal } : failed(GENERIC);
      }

      messages.push({ role: 'assistant', content: reply?.content ?? null, tool_calls: calls });
      for (const call of calls) {
        const result = await runTool(tools, call);
        // Some tools return the finished answer. The small model would only copy it again, and drops or garbles lines doing so.
        const finalStart = FINAL_ANSWER_TOOLS[call.function?.name ?? ''];
        if (finalStart && result.startsWith(finalStart)) return { text: result, ok: true, proposal };
        messages.push({ role: 'tool', tool_call_id: call.id, content: result } as Message);
      }
    }
    return failed('Maaf, ini terlalu panjang untuk saya selesaikan sekaligus. Coba dipersempit ya.');
  } catch (error) {
    // No answer at all: the Mac mini is off, asleep, outside Tailscale, or took longer than the timeout.
    console.error('[llm] request failed', redact((error as Error).message));
    return failed(UNREACHABLE);
  }
}
