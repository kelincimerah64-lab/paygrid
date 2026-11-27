import { promises as fs } from 'node:fs';
import { setTimeout as sleep } from 'node:timers/promises';

export interface ActionResult {
  ok: boolean;
  text: string;
}

/**
 * Asks the alert bot to restart by writing its request file, then waits for its status file to show a new,
 * connected process. No shell command and no extra privileges: the bot exits itself and its supervisor
 * (pm2 or scripts/keep-running.js) starts it again.
 */
export async function restartAlertBot(
  code: string,
  env: NodeJS.ProcessEnv = process.env,
  { timeoutMs = 90_000, pollMs = 3_000 } = {},
): Promise<ActionResult> {
  const request = env.ALERT_RESTART_FILE?.trim();
  const statusFile = env.ALERT_STATUS_FILE?.trim();
  if (!request || !statusFile) {
    return { ok: false, text: 'ALERT_RESTART_FILE atau ALERT_STATUS_FILE belum diisi, jadi tidak ada yang dijalankan.' };
  }

  const requestedAt = new Date();
  await fs.writeFile(request, JSON.stringify({ requestedAt: requestedAt.toISOString(), code }));

  for (const deadline = Date.now() + timeoutMs; Date.now() < deadline; ) {
    await sleep(pollMs);
    const status = await fs.readFile(statusFile, 'utf8').then(JSON.parse).catch(() => null);
    if (status?.connected && Date.parse(status.startedAt) >= requestedAt.getTime()) {
      return { ok: true, text: 'Bot alert sudah menyala lagi dan tersambung ke Discord.' };
    }
  }
  return { ok: false, text: 'Permintaan restart sudah dikirim, tapi bot alert belum melapor menyala lagi. Cek proses bot alert.' };
}
