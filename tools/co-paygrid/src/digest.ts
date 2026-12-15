// The daily summary of the Telegram group chats: PayGrid gives the last day of messages, the local model writes the summary.

export interface DigestGroup {
  title: string;
  messages: Array<{ time: string; name: string; text: string; has_photo: boolean; /** Our own people (CS, Tech Support, the bosses) rather than a merchant. */ team?: boolean; /** What the AI read from the picture, when it has by now. */ image_text?: string | null }>;
}

export interface DigestSettings {
  /** The PayGrid website and the token its API takes (the same one the balance reports use). */
  paygrid: { url: string; token: string };
  llm: { baseUrl: string; apiKey: string; model: string };
}

/** Of each group only the newest messages are used, each cut short, so one busy group cannot fill the whole prompt. */
const MAX_PROMPT_CHARS = 14_000;
const MAX_TEXT = 300;

const INSTRUCTION = `Kamu analis bisnis PayGrid. Di bawah ini obrolan 24 jam terakhir dari beberapa grup Telegram dan WhatsApp (merchant dan tim).
Tulis ringkasan untuk Koh Michael dalam bahasa Indonesia, hanya dari isi obrolan. Jangan mengarang.
Untuk setiap grup tulis: topik utama, masalah atau komplain yang menonjol, dan satu rekomendasi tindak lanjut bila ada.
Tutup dengan "Rekomendasi" untuk hal yang perlu dilihat lebih dulu. Singkat. Format WhatsApp: *tebal* untuk nama grup, tanpa tabel dan tanpa heading.
Pesan bertanda [foto: ...] memuat gambar; isi di dalam tanda itu adalah hasil bacaan AI atas gambarnya, jadi boleh dipakai. Tanda [foto] saja berarti gambarnya belum selesai dibaca; sebut ada foto, jangan menebak isinya.
Obrolan berasal dari grup Telegram dan grup WhatsApp saldo CS.
Pengirim bertanda [TIM] adalah orang tim kita (CS, Tech Support, atasan); pengirim tanpa tanda itu adalah merchant atau pihak luar.
Di setiap grup bedakan dengan jelas apa yang disampaikan merchant dan apa yang dijawab atau ditangani tim kita, dan sebut bila keluhan merchant belum dijawab tim.`;

/** The prompt, or null when nobody wrote anything. */
export function digestPrompt(groups: DigestGroup[]): string | null {
  const active = groups.filter((g) => g.messages.length > 0);
  if (active.length === 0) return null;
  const budget = Math.floor(MAX_PROMPT_CHARS / active.length);
  const blocks = active.map((group) => {
    const lines = group.messages.map((m) => {
      const text = m.text.replace(/\s+/g, ' ').slice(0, MAX_TEXT);
      const photo = m.has_photo ? (m.image_text ? `[foto: ${m.image_text.slice(0, MAX_TEXT)}]` : '[foto]') : '';
      return [`${m.time} ${m.name}${m.team ? ' [TIM]' : ''}:`, text, photo].filter(Boolean).join(' ');
    });
    // Keep the newest lines that fit.
    const kept: string[] = [];
    let used = 0;
    for (const line of lines.reverse()) {
      if (used + line.length > budget) break;
      kept.unshift(line);
      used += line.length + 1;
    }
    return `### ${group.title} (${group.messages.length} pesan${kept.length < group.messages.length ? `, ${kept.length} terbaru ditampilkan` : ''})\n${kept.join('\n')}`;
  });
  return `${INSTRUCTION}\n\n${blocks.join('\n\n')}`;
}

async function fetchGroups({ paygrid }: DigestSettings, fetchFn: typeof fetch): Promise<DigestGroup[]> {
  const response = await fetchFn(`${paygrid.url}/api/chat-digest?hours=24`, {
    headers: { Authorization: `Bearer ${paygrid.token}`, Accept: 'application/json' },
    signal: AbortSignal.timeout(20_000),
  });
  if (!response.ok) throw new Error(`PayGrid chat-digest answered ${response.status}`);
  return ((await response.json()) as { groups: DigestGroup[] }).groups;
}

/** Some reasoning models put their thinking in the answer between <think> tags. */
const stripThinking = (text: string) => text.replace(/<think>[\s\S]*?<\/think>/g, '').trim();

/** The message to send: the model's summary, or a plain line when there was nothing to summarize. Throws when the model fails. */
export async function dailyDigest(settings: DigestSettings, fetchFn: typeof fetch = fetch): Promise<string> {
  const prompt = digestPrompt(await fetchGroups(settings, fetchFn));
  if (!prompt) return 'Ringkasan grup: tidak ada obrolan di grup Telegram dalam 24 jam terakhir.';
  const { llm } = settings;
  const response = await fetchFn(`${llm.baseUrl}/chat/completions`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${llm.apiKey}` },
    body: JSON.stringify({ model: llm.model, messages: [{ role: 'user', content: prompt }], stream: false }),
    signal: AbortSignal.timeout(240_000),
  });
  if (!response.ok) throw new Error(`The AI answered ${response.status}`);
  const body = (await response.json()) as { choices?: Array<{ message?: { content?: string } }> };
  const text = stripThinking(body.choices?.[0]?.message?.content ?? '');
  if (!text) throw new Error('The AI wrote an empty summary');
  return `📋 *Ringkasan grup 24 jam terakhir*\n\n${text}`;
}
