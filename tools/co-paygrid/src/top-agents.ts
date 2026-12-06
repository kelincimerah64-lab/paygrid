import { runScript, wibDate, type ReportInput, type Runner } from './report.ts';

const SCRIPT = new URL('./top-agents.php', import.meta.url);

/** Every final top agents answer starts with this, so the agent loop can send it on as it is. */
export const TOP_AGENTS_PREFIX = 'Agen teratas';

interface AgentRow { agen: string; kode: string; merchant: number; jumlah: number; nominal: string }

/**
 * The top agents as the finished answer text, in the order asked for: by number of successful top-ups or by amount.
 * An agent is all its merchants together ("Agent 5758" is a merchant, not an agent). Written by code, not by the
 * model, because a small model drops and reorders rows when it copies a list. Without dates it covers today in WIB.
 */
export async function topAgents(
  by: 'jumlah' | 'nominal', input: Pick<ReportInput, 'from' | 'to'>, env: NodeJS.ProcessEnv = process.env, now = new Date(), run?: Runner,
): Promise<string> {
  const to = input.to ?? input.from ?? wibDate(now);
  const from = input.from ?? to;
  const report = await runScript(SCRIPT, { from, to, merchant: '' }, env, run);
  try {
    const data = JSON.parse(report);
    const rows: AgentRow[] = data[by === 'nominal' ? 'agen_urut_nominal' : 'agen_urut_jumlah'];
    if (!Array.isArray(rows) || rows.length === 0) return 'Belum ada top-up sukses pada periode itu.';
    const order = by === 'nominal' ? 'nominal top-up sukses terbesar' : 'jumlah top-up sukses terbanyak';
    const lines = rows.map((r, i) => `${i + 1}. ${r.agen} (${r.kode}): ${r.jumlah} transaksi, ${r.nominal}, ${r.merchant} merchant`);
    return `${TOP_AGENTS_PREFIX} (${data.periode_wib} WIB), urut ${order}:\n${lines.join('\n')}`;
  } catch {
    // Not a report but an error text ("Permintaan ditolak...", "Pengambilan data gagal..."): the model passes that on.
    return report;
  }
}
