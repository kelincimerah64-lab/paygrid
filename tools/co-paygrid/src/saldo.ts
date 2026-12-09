import type { IncomingMessage } from './whatsapp.ts';

export interface BalanceReport {
  /** "14:14", the time written in the message. */
  time: string;
  lines: Array<{ account: string; amount: number }>;
}

export interface SaldoConfig {
  groupId: string;
  url: string;
  token: string;
}

/** "4,665,659", "70.608" and "Rp 1.000,50" all become whole rupiah. */
export function parseAmount(raw: string): number {
  const decimals = raw.match(/^(.*\d)[.,]\d{1,2}$/);
  return Number((decimals ? decimals[1] : raw).replace(/\D/g, ''));
}

/** A "update saldo ... pukul 14.14:" message with one "Account : Rp amount" line per account, else null. No AI: the numbers are read by pattern. */
export function parseBalanceReport(text: string): BalanceReport | null {
  // WhatsApp bold (*...*) is dropped. The time is the first hh.mm on the "update saldo" line, so a typo in "pukul" does not matter.
  const rows = text.replace(/\*/g, '').split('\n');
  const header = rows.find((row) => /update\s+saldo/i.test(row))?.match(/(\d{1,2})[.:](\d{2})/);
  if (!header) return null;

  const lines = new Map<string, number>();
  for (const line of rows) {
    const found = line.match(/^[\s•·*\-–—]*(.+?)\s*:\s*(?:Rp\.?|IDR)?\s*(\d[\d.,]*)\s*$/i);
    if (found) lines.set(found[1].trim(), parseAmount(found[2]));
  }
  if (lines.size === 0) return null;

  return { time: `${header[1].padStart(2, '0')}:${header[2]}`, lines: [...lines].map(([account, amount]) => ({ account, amount })) };
}

/** Reads one group message. A balance report goes to PayGrid; nothing is ever written back to WhatsApp. Returns whether it was a report. */
export async function recordBalance(message: IncomingMessage, saldo: SaldoConfig, fetchFn: typeof fetch = fetch): Promise<boolean> {
  const report = parseBalanceReport(message.text);
  if (!report) return false;

  // The date is the day the message was sent (Jakarta); only the time is written in it.
  const day = new Date((message.sentAt ?? Date.now() / 1000) * 1000).toLocaleDateString('sv-SE', { timeZone: 'Asia/Jakarta' });
  const response = await fetchFn(`${saldo.url}/api/saldo-reports`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${saldo.token}` },
    body: JSON.stringify({
      message_id: message.id,
      reported_at: `${day}T${report.time}:00+07:00`,
      reporter_name: message.senderName || null,
      reporter_phone: message.sender || null,
      lines: report.lines,
    }),
    signal: AbortSignal.timeout(15_000),
  });
  if (!response.ok) throw new Error(`PayGrid refused the balance report (${response.status})`);
  return true;
}
