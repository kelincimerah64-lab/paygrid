import type { IncomingMessage } from './whatsapp.ts';

export interface BalanceReport {
  /** "14:14", the time written in the message. */
  time: string;
  /** "2026-12-09", from the "Tanggal: 09/12/2026" line; null when the message has none or it is not a date. */
  date: string | null;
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
  // WhatsApp also puts invisible joiners (U+2060, U+200B-U+200D, U+FEFF), and wraps a tagged name in isolates (U+2066-U+2069) next to the spaces of a pasted list, which would hide "1. Balance Monitoring" from the patterns.
  const rows = text.replace(/[\u200b-\u200d\u2060\ufeff\u2066-\u2069]/g, '').replace(/\*/g, '').split('\n');
  const headerRow = rows.find((row) => /update\s+(saldo|pukul)/i.test(row));
  const header = headerRow?.match(/(\d{1,2})[.:](\d{2})/);
  if (!header) return null;

  const lines = new Map<string, number>();
  const services: BalanceReport['services'] = [];
  const notes: string[] = [];
  let pic = '';
  let section = '';
  // "(Inacash)" of a heading like "1. Service Cash in & Cash Out (Inacash)": the same service name can appear under two of them.
  let sectionLabel = '';
  rows.forEach((row, i) => {
    const found = row.match(/^[\s•·*\-–—]*(.+?)\s*:\s*(?:Rp\.?|IDR)?\s*(\d[\d.,]*)\s*$/i);
    // "Update Pukul: 20.05" looks like an account with an amount, so the header row is never read as one.
    if (found && row !== headerRow) lines.set(found[1].trim(), parseAmount(found[2]));

    // "1. Balance Monitoring", "2. Service Status Monitoring", "3. Remarks / Notes" start a section; "PIC CS: [name]" ends the last one.
    if (/^\s*\d+\.\s/.test(row)) {
      section = /service/i.test(row) ? 'service' : /remark|note/i.test(row) ? 'notes' : '';
      sectionLabel = row.match(/\(([^()]+)\)\s*$/)?.[1].trim() ?? '';
    } else if (/^[\s•·\-–—]*PIC(\s*CS)?\s*(:|$)/i.test(row)) {
      // The name is after the colon or on the next line; lines right below it (a second CS) belong to it, up to a blank line.
      const inline = row.split(':').slice(1).join(':').trim();
      const after = rows.slice(i + 1);
      const block = after.slice(inline ? 0 : Math.max(0, after.findIndex((r) => r.trim())));
      const end = block.findIndex((r) => !r.trim());
      pic = [inline, ...(end < 0 ? block : block.slice(0, end))].map((n) => n.replace(/[[\]]/g, '').trim()).filter(Boolean).join(' / ');
      section = '';
    } else if (section === 'service') {
      // The status is after the last colon: "WD Jalur Nobu (inacash): BIFAST, RTOL, Ewallet : AMAN" is one service.
      const service = row.match(/^[\s•·\-–—]*(.+?)\s*:\s*([^:\s][^:]*?)\s*$/);
      if (service) {
        const name = service[1].trim();
        services.push({ name: sectionLabel && !name.toLowerCase().includes(sectionLabel.toLowerCase()) ? `${name} (${sectionLabel})` : name, status: service[2].replace(/[[\]]/g, '').trim() });
      }
    } else if (section === 'notes') {
      const note = row.replace(/^[\s•·\-–—]+/, '').replace(/\s+/g, ' ').trim();
      if (note) notes.push(note);
    }
  });
  if (lines.size === 0) return null;

  const written = rows.join('\n').match(/tanggal\s*:?\s*\[?\s*(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})/i);
  const date = written ? `${written[3]}-${written[2].padStart(2, '0')}-${written[1].padStart(2, '0')}` : null;

  return {
    time: `${header[1].padStart(2, '0')}:${header[2]}`,
    date: date && !Number.isNaN(Date.parse(date)) && new Date(date).toISOString().startsWith(date) ? date : null,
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

  // The date written in the report ("Tanggal"), unless it is missing or more than a day away from the day it was sent (Jakarta): then a typo is likelier than a late report.
  const sentDay = new Date((message.sentAt ?? Date.now() / 1000) * 1000).toLocaleDateString('sv-SE', { timeZone: 'Asia/Jakarta' });
  const day = report.date && Math.abs(Date.parse(report.date) - Date.parse(sentDay)) <= 86_400_000 ? report.date : sentDay;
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
