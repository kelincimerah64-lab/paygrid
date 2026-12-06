import { promises as fs } from 'node:fs';

const TIMEOUT_MS = 10_000;
const SLOW_MS = 3_000;
/** The server watch writes its file every 2 minutes, so an older one means the watch stopped. */
const STALE_MS = 6 * 60_000;

/** The file tools/server-watch/watch.sh writes. Only the fields used here. */
interface WatchStatus {
  updatedAt: string;
  db?: { connections: number | null; max: number | null };
  stuck?: number | null;
  webhook?: { pending: number | null; errorMessage?: string; errorAgeSeconds?: number | null };
  alertbot?: string;
  disk?: { freeMb: number | null; usedPercent: number | null };
  problems?: string[];
}

const PROBLEM_LABEL: Record<string, string> = {
  db: 'koneksi database', stuck: 'proses tiket otomatis menumpuk', webhook: 'webhook Telegram', alertbot: 'bot alert Discord',
};

/** "web=https://x/,mobile=https://x/mobile/login" -> [{ name, url }]. Anything that is not an http(s) URL is dropped. */
export function parseEndpoints(raw: string | undefined): Array<{ name: string; url: string }> {
  return (raw ?? '').split(',').flatMap((entry) => {
    const at = entry.indexOf('=');
    const name = entry.slice(0, at).trim();
    const url = entry.slice(at + 1).trim();
    return at > 0 && name && /^https?:\/\/[^\s]+$/.test(url) ? [{ name, url }] : [];
  });
}

const wib = (iso: string) => `${new Date(iso).toLocaleString('sv-SE', { timeZone: 'Asia/Jakarta' })} WIB`;

/**
 * Is the PayGrid web, the mobile pages and the Telegram bot up? One GET per listed address (nothing is sent or
 * changed), plus what the server watch last saw: database connections, stuck jobs, the Telegram webhook and the
 * alert bot. Read-only.
 */
export async function healthReport(env: NodeJS.ProcessEnv = process.env, now = new Date(), fetchFn: typeof fetch = fetch): Promise<string> {
  const parts: string[] = [];

  const endpoints = parseEndpoints(env.HEALTH_URLS);
  if (endpoints.length === 0) {
    parts.push('Alamat web dan mobile belum diisi (HEALTH_URLS), jadi tidak dicek.');
  } else {
    const lines = await Promise.all(endpoints.map(async ({ name, url }) => {
      const started = Date.now();
      try {
        // A redirect (the login page of the web) is a healthy answer; following it would only test another page.
        const response = await fetchFn(url, { redirect: 'manual', signal: AbortSignal.timeout(TIMEOUT_MS) });
        const ms = Date.now() - started;
        const ok = response.status < 400;
        return `${ok ? (ms > SLOW_MS ? 'LAMBAT' : 'OK') : 'BERMASALAH'} | ${name} | HTTP ${response.status} | ${ms} ms`;
      } catch (error) {
        const timedOut = (error as Error).name === 'TimeoutError';
        return `MATI | ${name} | ${timedOut ? `tidak menjawab dalam ${TIMEOUT_MS / 1000} detik` : 'tidak tersambung'}`;
      }
    }));
    parts.push(`Cek alamat (GET):\n${lines.join('\n')}`);
  }

  const file = env.WATCH_STATUS_FILE?.trim();
  if (!file) {
    parts.push('Pemantau server: WATCH_STATUS_FILE belum diisi, jadi database, webhook, dan bot alert tidak diketahui.');
  } else {
    try {
      const status = JSON.parse(await fs.readFile(file, 'utf8')) as WatchStatus;
      if (now.getTime() - Date.parse(status.updatedAt) > STALE_MS) {
        parts.push(`Pemantau server: TIDAK memperbarui sejak ${wib(status.updatedAt)}. Datanya di bawah mungkin sudah lama.`);
      }
      const problems = (status.problems ?? []).map((key) => PROBLEM_LABEL[key] ?? key);
      parts.push([
        `Pemantau server (${wib(status.updatedAt)}): ${problems.length ? `MASALAH: ${problems.join(', ')}` : 'tidak ada masalah'}`,
        `Koneksi database: ${status.db?.connections ?? '?'} dari ${status.db?.max ?? '?'}`,
        `Proses tiket otomatis berjalan: ${status.stuck ?? '?'}`,
        `Webhook Telegram: ${status.webhook?.pending ?? '?'} pesan tertunda${status.webhook?.errorMessage && (status.webhook.errorAgeSeconds ?? Infinity) < 900 ? `, error terbaru: ${status.webhook.errorMessage}` : ', tanpa error baru'}`,
        `Bot alert Discord: ${status.alertbot ?? '?'}`,
        // An older watch script does not write the disk yet; say so instead of showing "?".
        status.disk?.freeMb == null
          ? 'Disk server: belum dilaporkan pemantau server.'
          : `Disk server: sisa ${(status.disk.freeMb / 1024).toFixed(1)} GB (${status.disk.usedPercent ?? '?'}% terpakai)`,
      ].join('\n'));
    } catch (error) {
      parts.push(`Pemantau server: file tidak terbaca (${(error as NodeJS.ErrnoException).code ?? 'rusak'}).`);
    }
  }

  return parts.join('\n\n');
}
