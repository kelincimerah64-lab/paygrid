import { runScript, wibDate, type ReportInput, type Runner } from './report.ts';

const SCRIPT = new URL('./withdrawals.php', import.meta.url);
const PROBLEMS_SCRIPT = new URL('./withdrawal-problems.php', import.meta.url);

/**
 * Looks across all merchants for withdrawals that need attention: the same destination failing over and over,
 * merchants where most attempts fail, and items stuck in pending. Without dates it covers yesterday and today.
 * Only run when someone asks; nothing is sent on its own.
 */
export async function withdrawalProblems(
  input: Pick<ReportInput, 'from' | 'to'>, env: NodeJS.ProcessEnv = process.env, now = new Date(), run?: Runner,
): Promise<string> {
  const to = input.to ?? wibDate(now);
  const from = input.from ?? wibDate(new Date(`${to}T12:00:00+07:00`), 1);
  return runScript(PROBLEMS_SCRIPT, { from, to, merchant: '' }, env, run);
}

/**
 * Why one merchant's withdrawals fail: counts by status, the largest groups of failures with how many
 * destinations they hit and how often they were retried, and what is still pending. Without dates it covers
 * the last seven days.
 */
export async function withdrawalCheck(
  input: ReportInput & { merchant: string }, env: NodeJS.ProcessEnv = process.env, now = new Date(), run?: Runner,
): Promise<string> {
  const merchant = input.merchant?.trim() ?? '';
  if (!merchant) return 'Permintaan ditolak: sebutkan nama merchant.';
  const to = input.to ?? wibDate(now);
  const from = input.from ?? wibDate(new Date(`${to}T12:00:00+07:00`), 6);
  return runScript(SCRIPT, { from, to, merchant }, env, run);
}
