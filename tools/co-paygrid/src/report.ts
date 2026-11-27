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
}

const base64 = (value: string) => Buffer.from(value, 'utf8').toString('base64');
const isDate = (value: string) => /^\d{4}-\d\d-\d\d$/.test(value) && new Date(`${value}T00:00:00Z`).toISOString().startsWith(value);

/** Today in WIB, or a number of days before it, as YYYY-MM-DD. */
export const wibDate = (now: Date, daysAgo = 0) =>
  new Date(now.getTime() - daysAgo * 86_400_000).toLocaleDateString('sv-SE', { timeZone: 'Asia/Jakarta' });

/** Totals about PayGrid. Without dates it covers today. */
export async function paygridReport(input: ReportInput, env: NodeJS.ProcessEnv = process.env, now = new Date(), run: Runner = execute): Promise<string> {
  const to = input.to ?? input.from ?? wibDate(now);
  const from = input.from ?? to;
  return runScript(SCRIPT, { from, to, merchant: input.merchant?.trim() ?? '' }, env, run);
}

/**
 * Runs one of the fixed read-only PHP scripts inside the app: over ssh (DATA_SSH=user@host, from a laptop) or
 * in the local app folder (DATA_LOCAL=true, on the server). The model picks only the dates and a merchant
 * name; they are checked here and reach the script as encoded data, never as code.
 */
export async function runScript(
  scriptFile: URL, { from, to, merchant }: Required<ReportInput>, env: NodeJS.ProcessEnv = process.env, run: Runner = execute,
): Promise<string> {
  if (!isDate(from) || !isDate(to)) return 'Permintaan ditolak: tanggal harus berformat YYYY-MM-DD.';
  const days = (Date.parse(to) - Date.parse(from)) / 86_400_000 + 1;
  if (days < 1 || days > MAX_DAYS) return `Permintaan ditolak: rentang harus 1 sampai ${MAX_DAYS} hari, "from" tidak boleh setelah "to".`;
  if (merchant && !/^[\p{L}\p{N} .|_-]{2,40}$/u.test(merchant)) return 'Permintaan ditolak: nama merchant hanya boleh huruf, angka, spasi, titik, garis, atau |.';

  return runPhp(scriptFile, { from, to, merchant }, env, run);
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
