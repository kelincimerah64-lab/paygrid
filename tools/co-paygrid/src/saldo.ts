import type { IncomingMessage } from './whatsapp.ts';

export interface BalanceReport {
  /** "14:14", the time written in the message. */
  time: string;
  lines: Array<{ account: string; amount: number }>;
  /** "WD Jalur INA" : "AMAN", from a "Service Status" section. Empty when the report has none. */
  services: Array<{ name: string; status: string }>;
  /** The "Remarks / Notes" section on one line, and the "PIC CS" name. Empty when absent. */
  remarks: string;
  pic: string;
}

export interface SaldoConfig {
  groupIds: string[];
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
  // WhatsApp bold (*...*) is dropped. The time is the first hh.mm on the "update saldo" (or "Update Pukul: [12:05 WIB]") line, so a typo in "pukul" does not matter.
  const rows = text.replace(/\*/g, '').split('\n');
  const headerRow = rows.find((row) => /update\s+(saldo|pukul)/i.test(row));
  const header = headerRow?.match(/(\d{1,2})[.:](\d{2})/);
  if (!header) return null;

  const lines = new Map<string, number>();
  const services: BalanceReport['services'] = [];
  const notes: string[] = [];
  let pic = '';
  let section = '';
  rows.forEach((row, i) => {
    const found = row.match(/^[\s•·*\-–—]*(.+?)\s*:\s*(?:Rp\.?|IDR)?\s*(\d[\d.,]*)\s*$/i);
    // "Update Pukul: 20.05" looks like an account with an amount, so the header row is never read as one.
    if (found && row !== headerRow) lines.set(found[1].trim(), parseAmount(found[2]));

    // "1. Balance Monitoring", "2. Service Status Monitoring", "3. Remarks / Notes" start a section; "PIC CS: [name]" ends the last one.
    if (/^\s*\d+\.\s/.test(row)) section = /service/i.test(row) ? 'service' : /remark|note/i.test(row) ? 'notes' : '';
    else if (/PIC\s*CS/i.test(row)) {
      // The name is after the colon or on the next line; lines right below it (a second CS) belong to it, up to a blank line.
      const inline = row.split(':').slice(1).join(':').trim();
      const after = rows.slice(i + 1);
      const block = after.slice(inline ? 0 : Math.max(0, after.findIndex((r) => r.trim())));
      const end = block.findIndex((r) => !r.trim());
      pic = [inline, ...(end < 0 ? block : block.slice(0, end))].map((n) => n.replace(/[[\]]/g, '').trim()).filter(Boolean).join(' / ');
      section = '';
    } else if (section === 'service') {
      const service = row.match(/^[\s•·\-–—]*(.+?)\s*:\s*(\S.*?)\s*$/);
      if (service) services.push({ name: service[1].trim(), status: service[2].replace(/[[\]]/g, '').trim() });
    } else if (section === 'notes') {
      const note = row.replace(/^[\s•·\-–—]+/, '').replace(/\s+/g, ' ').trim();
      if (note) notes.push(note);
    }
  });
  if (lines.size === 0) return null;

  return {
    time: `${header[1].padStart(2, '0')}:${header[2]}`,
    lines: [...lines].map(([account, amount]) => ({ account, amount })),
    services,
    remarks: notes.join(' '),
    pic,
  };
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
      services: report.services,
      remarks: report.remarks || null,
      pic: report.pic || null,
    }),
    signal: AbortSignal.timeout(15_000),
  });
  if (!response.ok) throw new Error(`PayGrid refused the balance report (${response.status})`);
  return true;
}
