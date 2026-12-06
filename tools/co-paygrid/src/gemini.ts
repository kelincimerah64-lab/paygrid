import { z } from 'zod';
import { INVESTIGATE_PROMPT, type AgentReply } from './agent.ts';
import type { Turn } from './chat.ts';
import type { Config, Member } from './config.ts';
import { redact } from './guard.ts';
import { loadKnowledge } from './knowledge.ts';
import type { Proposal } from './requests.ts';
import { paygridToolList } from './tools.ts';

const API = 'https://generativelanguage.googleapis.com/v1beta/models';
const MAX_TURNS = 10;
const RETRIES = 2;

export const PROPOSAL_NOTE = `## Usulan
Usulan tidak dikirim untuk disetujui dan tidak dijalankan, jadi jangan menulis "menunggu persetujuan".`;

export const LOCAL_NOTE = `## Mode tes
Kamu membaca salinan kode dan log di laptop pengembang, BUKAN server produksi. Kalau menjawab soal kondisi, status, atau log, sebutkan itu sekali, singkat. Jangan disebut di obrolan lain.
Pengecualian: angka dari get_paygrid_report adalah data live server produksi, jadi jangan sebut "mode tes" untuk angka itu.`;

type Tool = ReturnType<typeof paygridToolList>[number];
interface FunctionCall { id?: string; name: string; args?: unknown }
interface Part { text?: string; thought?: boolean; functionCall?: FunctionCall }

export interface GeminiSettings {
  gemini: NonNullable<Config['gemini']>;
  paygridDir: string;
  /** True when the app folder is a developer copy, not the live server. */
  localTest?: boolean;
  /** Earlier turns of the same chat, oldest first. */
  history?: Turn[];
}

const failed = (text: string): AgentReply => ({ text, ok: false });
const GENERIC = 'Maaf, saya gagal memproses ini. Farrel bisa cek log agent.';

/** Runs one tool the model asked for. Every problem becomes text the model can react to. */
async function runTool(tools: Tool[], call: FunctionCall): Promise<string> {
  const tool = tools.find((t) => t.name === call.name);
  if (!tool) return `Unknown tool: ${call.name}`;
  const args = z.object(tool.inputSchema).safeParse(call.args ?? {});
  if (!args.success) return `Invalid arguments: ${args.error.message}`;
  console.log(`[gemini] tool ${call.name} ${redact(JSON.stringify(args.data)).slice(0, 300)}`);
  try {
    const result = await tool.handler(args.data as never, {});
    return result.content.map((c) => (c.type === 'text' ? c.text : '')).join('\n');
  } catch (error) {
    return `Tool failed: ${redact((error as Error).message)}`;
  }
}

/** The same read-only investigation as the Claude agent, on the Gemini API. */
export async function investigateGemini(
  settings: GeminiSettings, member: Member, message: string, fetchFn: typeof fetch = fetch, retryMs = 3000,
): Promise<AgentReply> {
  let proposal: Proposal | undefined;
  const tools: Tool[] = paygridToolList(settings.paygridDir, (p) => { proposal ??= p; });
  const functionDeclarations = tools.map((t) => ({
    name: t.name, description: t.description, parametersJsonSchema: z.toJSONSchema(z.object(t.inputSchema)),
  }));
  const contents: unknown[] = [
    ...(settings.history ?? []).flatMap((turn) => [
      { role: 'user', parts: [{ text: turn.question }] },
      { role: 'model', parts: [{ text: turn.answer }] },
    ]),
    { role: 'user', parts: [{ text: `Pengirim: ${member.name} (peran: ${member.role})\nPesan: ${message}` }] },
  ];

  const ask = async (): Promise<Response> => {
    for (let attempt = 0; ; attempt++) {
      const response = await fetchFn(`${API}/${settings.gemini.model}:generateContent`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'x-goog-api-key': settings.gemini.apiKey },
        body: JSON.stringify({
          systemInstruction: { parts: [{ text: [
            INVESTIGATE_PROMPT, PROPOSAL_NOTE, ...(settings.localTest ? [LOCAL_NOTE] : []),
            ...[await loadKnowledge()].filter(Boolean),
            // So "kemarin" or "bulan ini" can be turned into dates.
            `Tanggal hari ini (WIB): ${new Date().toLocaleDateString('sv-SE', { timeZone: 'Asia/Jakarta' })}`,
          ].join('\n\n') }] },
          contents,
          tools: [{ functionDeclarations }],
        }),
        signal: AbortSignal.timeout(90_000),
      });
      if (![500, 503].includes(response.status) || attempt >= RETRIES) return response;
      await new Promise((resolve) => setTimeout(resolve, retryMs * (attempt + 1)));
    }
  };

  try {
    for (let turn = 0; turn < MAX_TURNS; turn++) {
      const response = await ask();
      if (!response.ok) {
        console.error(`[gemini] answered ${response.status}`, redact(await response.text()).slice(0, 500));
        return failed(response.status === 429 ? 'Maaf, kuota gratis Gemini sedang habis. Coba lagi nanti.' : GENERIC);
      }
      const body = (await response.json()) as { candidates?: Array<{ content?: { parts?: Part[] } }> };
      const content = body.candidates?.[0]?.content;
      const parts = content?.parts ?? [];
      const calls = parts.flatMap((part) => (part.functionCall ? [part.functionCall] : []));

      if (calls.length === 0) {
        const text = parts.filter((part) => !part.thought).map((part) => part.text ?? '').join('').trim();
        return text ? { text: redact(text), ok: true, proposal } : failed(GENERIC);
      }

      // Echo the model turn unchanged: it carries the thought signature the API checks.
      contents.push(content);
      const results = [];
      for (const call of calls) {
        results.push({ functionResponse: { id: call.id, name: call.name, response: { result: await runTool(tools, call) } } });
      }
      contents.push({ role: 'user', parts: results });
    }
    return failed('Maaf, ini terlalu panjang untuk saya selesaikan sekaligus. Coba dipersempit ya.');
  } catch (error) {
    console.error('[gemini] request failed', redact((error as Error).message));
    return failed(GENERIC);
  }
}
