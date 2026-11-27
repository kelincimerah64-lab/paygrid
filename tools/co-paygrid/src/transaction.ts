import { runPhp, type Runner } from './report.ts';

const SCRIPT = new URL('./transaction.php', import.meta.url);

/**
 * One top-up or withdrawal by its gateway id, reference or RRN. The start of a gateway id or reference is
 * enough (at least 6 characters), so an id cut off in a chat still works.
 */
export async function findTransaction(input: { id: string }, env: NodeJS.ProcessEnv = process.env, run?: Runner): Promise<string> {
  const id = (input.id ?? '').replace(/[`"'\s]+$|^[`"'\s]+/g, '').replace(/(…|\.{2,})$/, '');
  if (!/^[A-Za-z0-9-]([A-Za-z0-9_-]{5,79})$/.test(id)) {
    return 'Permintaan ditolak: ID harus 6 sampai 80 karakter (huruf, angka, garis).';
  }
  return runPhp(SCRIPT, { id }, env, run);
}
