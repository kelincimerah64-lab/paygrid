import { promises as fs } from 'node:fs';

/** The bot writes its file every minute, so an older one means it stopped. */
const STALE_MS = 3 * 60_000;

interface Status {
  countingSince: string;
  startedAt: string;
  updatedAt: string;
  connected: boolean;
  channels: string[];
  sent: number;
  failed: number;
  skipped: number;
  recent: Array<{ at: string; result: string; channel?: string; title: string; error?: string }>;
}

const wib = (iso: string) => `${new Date(iso).toLocaleString('sv-SE', { timeZone: 'Asia/Jakarta' })} WIB`;

/**
 * What the Discord to WhatsApp alert bot is doing: from the status file it writes (same machine), and from
 * WAHA for the session it sends with. Read-only.
 */
export async function alertBotReport(env: NodeJS.ProcessEnv = process.env, now = new Date(), fetchFn: typeof fetch = fetch): Promise<string> {
  const parts: string[] = [];

  const file = env.ALERT_STATUS_FILE?.trim();
  if (!file) {
    parts.push('Status bot alert: ALERT_STATUS_FILE belum diisi, jadi tidak diketahui.');
  } else {
    try {
      const status = JSON.parse(await fs.readFile(file, 'utf8')) as Status;
      const running = now.getTime() - Date.parse(status.updatedAt) < STALE_MS;
      parts.push([
        `Bot alert: ${running ? (status.connected ? 'BERJALAN, tersambung Discord' : 'BERJALAN, TIDAK tersambung Discord') : 'TIDAK BERJALAN'}`,
        `Kabar terakhir ${wib(status.updatedAt)}, jalan sejak ${wib(status.startedAt)}`,
        `Channel dipantau: ${status.channels.join(', ') || '-'}`,
        `Sejak ${wib(status.countingSince)}: terkirim ${status.sent}, gagal ${status.failed}, dilewati ${status.skipped} (tidak cocok kata kunci)`,
        'Alert terbaru:',
        ...(status.recent.length
          ? status.recent.slice(-10).map((a) => [wib(a.at), a.result, `#${a.channel ?? '?'}`, a.title, a.error].filter(Boolean).join(' | '))
          : ['belum ada']),
      ].join('\n'));
    } catch (error) {
      parts.push(`Status bot alert: file tidak terbaca (${(error as NodeJS.ErrnoException).code ?? 'rusak'}). Bot mungkin belum pernah jalan di mesin ini.`);
    }
  }

  if (env.WAHA_URL && env.WAHA_API_KEY) {
    const session = env.ALERT_WAHA_SESSION?.trim() || 'Alert_Wa';
    try {
      const response = await fetchFn(`${env.WAHA_URL.replace(/\/+$/, '')}/api/sessions/${encodeURIComponent(session)}`, {
        headers: { 'X-Api-Key': env.WAHA_API_KEY }, signal: AbortSignal.timeout(10_000),
      });
      const info = (await response.json()) as { status?: string };
      parts.push(`Sesi WhatsApp ${session}: ${response.ok ? info.status : `tidak terbaca (${response.status})`}`);
    } catch (error) {
      parts.push(`Sesi WhatsApp ${session}: tidak terbaca (${(error as Error).message})`);
    }
  }

  return parts.join('\n\n');
}
