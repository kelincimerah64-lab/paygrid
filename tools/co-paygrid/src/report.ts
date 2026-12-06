import { execFile } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { promisify } from 'node:util';

const MAX_DAYS = 92;
const SCRIPT = new URL('./report.php', import.meta.url);

export type Runner = (file: string, args: string[], cwd?: string) => Promise<string>;

const execute: Runner = async (file, args, cwd) => {
  const running = promisify(execFile)(file, args, { cwd, timeout: 90_000, maxBuffer: 2 * 1024 * 1024 });
  // tinker would otherwise keep waiting for input.
  running.child.stdin?.end();
  return (await running).stdout;
};

export interface ReportInput {
  from?: string;
  to?: string;
  merchant?: string;
  /** The merchants of the agents whose name or code contains this (only the report script uses it). */
  agent?: string;
}

const base64 = (value: string) => Buffer.from(value, 'utf8').toString('base64');
const isDate = (value: string) => /^\d{4}-\d\d-\d\d$/.test(value) && new Date(`${value}T00:00:00Z`).toISOString().startsWith(value);

/** Today in WIB, or a number of days before it, as YYYY-MM-DD. */
export const wibDate = (now: Date, daysAgo = 0) =>
  new Date(now.getTime() - daysAgo * 86_400_000).toLocaleDateString('sv-SE', { timeZone: 'Asia/Jakarta' });

type Ranked = Array<{ merchant: string; jumlah: number; nominal: string }>;

/**
 * A small model garbles a long JSON when it summarises it, and re-sorts lists wrongly. So the two top merchant
 * rankings are also written out as ready-to-copy lines, first in the report, each already in its own order.
 * A report without them, or an error text, is unchanged.
 */
function withTopLists(report: string): string {
  try {
    const data = JSON.parse(report);
    const lines = (title: string, rows: unknown) => Array.isArray(rows) && rows.length
      ? { [title]: (rows as Ranked).map((m, i) => `${i + 1}. ${m.merchant}: ${m.jumlah} transaksi, ${m.nominal}`).join('\n') }
      : {};
    const lists = {
      ...lines('merchant_urut_nominal_siap_tulis', data.merchant_volume_tertinggi),
      ...lines('merchant_urut_jumlah_transaksi_siap_tulis', data.merchant_transaksi_terbanyak),
    };
    if (Object.keys(lists).length === 0) return report;
    // The lines carry the same rows, so the raw arrays go: a shorter result keeps the small model fast.
    const { merchant_volume_tertinggi: _nominal, merchant_transaksi_terbanyak: _count, ...rest } = data;
    return JSON.stringify({ ...lists, ...rest });
  } catch {
    return report;
  }
}

/** Every final top merchants answer starts with this, so the agent loop can send it on as it is. */
export const TOP_MERCHANTS_PREFIX = 'Merchant teratas';

/**
 * The top merchants as the finished answer text, in the order asked for: by number of successful top-ups or by
 * amount. Written by code, not by the model, because a small model drops and reorders rows when it copies a list.
 */
export async function topMerchants(
  by: 'jumlah' | 'nominal', input: ReportInput, env: NodeJS.ProcessEnv = process.env, now = new Date(), run: Runner = execute,
): Promise<string> {
  const report = await paygridReport(input, env, now, run);
  try {
    const data = JSON.parse(report);
    const list = data[by === 'nominal' ? 'merchant_urut_nominal_siap_tulis' : 'merchant_urut_jumlah_transaksi_siap_tulis'];
    if (typeof list !== 'string') return 'Belum ada top-up sukses pada periode itu.';
    const order = by === 'nominal' ? 'nominal top-up sukses terbesar' : 'jumlah top-up sukses terbanyak';
    return `${TOP_MERCHANTS_PREFIX} (${data.periode_wib} WIB), urut ${order}:\n${list}`;
  } catch {
    // Not a report but an error text ("Pengambilan data gagal..."): the model passes that on.
    return report;
  }
}

/** Every final agent fee answer starts with this, so the agent loop can send it on as it is. */
export const AGENT_FEE_PREFIX = 'Fee agen';

interface FeeReport {
  periode_wib: string;
  merchant?: { jumlah: number };
  topup_per_status?: Array<{ status: string; jumlah: number; nominal: string }>;
  withdrawal_per_status?: Array<{ status: string; jumlah: number; nominal: string }>;
  total_fee?: { topup_sukses: string; withdrawal_selesai: string };
  fee_topup_sukses_per_merchant?: Array<{ merchant: string; fee: string }>;
  agen_cocok?: Array<{ kode: string; nama: string }>;
}

/**
 * The fee of one agent over a period as the finished answer text: fee kept from successful top-ups and from completed
 * withdrawals, and the top-up fee merchant by merchant. Written by code, not by the model, which garbles such lists.
 */
export async function agentFee(
  input: ReportInput & { agent: string }, env: NodeJS.ProcessEnv = process.env, now = new Date(), run: Runner = execute,
): Promise<string> {
  const report = await paygridReport(input, env, now, run);
  try {
    const data: FeeReport = JSON.parse(report);
    const agents = data.agen_cocok ?? [];
    if (agents.length === 0) return `${AGENT_FEE_PREFIX} "${input.agent.trim()}": agen tidak ditemukan.`;
    const success = data.topup_per_status?.find((row) => row.status === 'success');
    const completed = data.withdrawal_per_status?.find((row) => row.status === 'COMPLETED');
    const perMerchant = (data.fee_topup_sukses_per_merchant ?? []).map((row, i) => `${i + 1}. ${row.merchant}: ${row.fee}`);
    return [
      `${AGENT_FEE_PREFIX} ${agents.map((a) => `${a.nama} (${a.kode})`).join(' + ')}, ${data.periode_wib} WIB, ${data.merchant?.jumlah ?? 0} merchant:`,
      `Fee top-up sukses: ${data.total_fee?.topup_sukses ?? 'Rp 0'} (${success?.jumlah ?? 0} transaksi, nominal ${success?.nominal ?? 'Rp 0'})`,
      `Fee withdrawal selesai: ${data.total_fee?.withdrawal_selesai ?? 'Rp 0'} (${completed?.jumlah ?? 0} withdrawal, nominal ${completed?.nominal ?? 'Rp 0'})`,
      ...(perMerchant.length ? ['Fee top-up per merchant:', ...perMerchant] : []),
      ...(agents.length > 1 ? [`Catatan: ${agents.length} agen cocok dengan nama itu, angkanya gabungan.`] : []),
    ].join('\n');
  } catch {
    // Not a report but an error text ("Permintaan ditolak...", "Pengambilan data gagal..."): the model passes that on.
    return report;
  }
}

/** Totals about PayGrid. Without dates it covers today. */
export async function paygridReport(input: ReportInput, env: NodeJS.ProcessEnv = process.env, now = new Date(), run: Runner = execute): Promise<string> {
  const to = input.to ?? input.from ?? wibDate(now);
  const from = input.from ?? to;
  return withTopLists(await runScript(SCRIPT, { from, to, merchant: input.merchant?.trim() ?? '', agent: input.agent?.trim() ?? '' }, env, run));
}

/**
 * Runs one of the fixed read-only PHP scripts inside the app: over ssh (DATA_SSH=user@host, from a laptop) or
 * in the local app folder (DATA_LOCAL=true, on the server). The model picks only the dates and a merchant
 * name; they are checked here and reach the script as encoded data, never as code.
 */
export async function runScript(
  scriptFile: URL, { from, to, merchant, agent = '' }: Required<Omit<ReportInput, 'agent'>> & Pick<ReportInput, 'agent'>,
  env: NodeJS.ProcessEnv = process.env, run: Runner = execute,
): Promise<string> {
  if (!isDate(from) || !isDate(to)) return 'Permintaan ditolak: tanggal harus berformat YYYY-MM-DD.';
  const days = (Date.parse(to) - Date.parse(from)) / 86_400_000 + 1;
  if (days < 1 || days > MAX_DAYS) return `Permintaan ditolak: rentang harus 1 sampai ${MAX_DAYS} hari, "from" tidak boleh setelah "to".`;
  if (merchant && !/^[\p{L}\p{N} .|_-]{2,40}$/u.test(merchant)) return 'Permintaan ditolak: nama merchant hanya boleh huruf, angka, spasi, titik, garis, atau |.';
  if (agent && !/^[\p{L}\p{N} .|_-]{2,40}$/u.test(agent)) return 'Permintaan ditolak: nama agen hanya boleh huruf, angka, spasi, titik, garis, atau |.';

  // The agent only travels along when given, so the other scripts get the same parameters as before.
  return runPhp(scriptFile, { from, to, merchant, ...(agent ? { agent } : {}) }, env, run);
}

/** Runs a fixed script with parameters the caller has already checked. */
export async function runPhp(
  scriptFile: URL, input: Record<string, string>, env: NodeJS.ProcessEnv = process.env, run: Runner = execute,
): Promise<string> {
  const ssh = env.DATA_SSH?.trim() ?? '';
  const overSsh = /^[\w.-]+@[\w.-]+$/.test(ssh);
  if (!overSsh && env.DATA_LOCAL !== 'true') return 'Data PayGrid belum disambungkan (DATA_SSH atau DATA_LOCAL belum diisi).';

  const params = base64(JSON.stringify(input));
  const script = `$P = json_decode(base64_decode('${params}'), true);\n${readFileSync(scriptFile, 'utf8')}`;
  const code = `eval(base64_decode('${base64(script)}'));`;

  try {
    const output = overSsh
      // -n: ssh never waits on this process's input.
      ? await run('ssh', ['-n', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=15', ssh, `cd /var/www/paygrid && php artisan tinker --execute="${code}"`])
      : await run(env.PHP_BIN || 'php', ['artisan', 'tinker', `--execute=${code}`], env.PAYGRID_DIR);
    const line = output.split('\n').find((l) => l.startsWith('REPORT:'));
    if (line) return line.slice('REPORT:'.length).trim();
    console.error('[report] no report line', output.slice(0, 300));
  } catch (error) {
    // The message holds the whole command; only its kind is worth logging.
    console.error('[report] failed', (error as NodeJS.ErrnoException).code ?? 'error');
  }
  return 'Pengambilan data gagal. Farrel bisa cek log agent.';
}
