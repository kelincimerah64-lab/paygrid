import { promises as fs } from 'node:fs';

const DIR = new URL('../knowledge/', import.meta.url);
/** A 9B model loses the thread on a long prompt, so the notes are capped. Oldest files are cut first. */
const MAX_CHARS = 6_000;

/**
 * The notes in tools/co-paygrid/knowledge/*.md, as one prompt section. Plain files read at every question, so a note
 * added today (or pulled by git) is known on the next message. Empty when there are none.
 */
export async function loadKnowledge(dir: URL = DIR): Promise<string> {
  let names: string[];
  try {
    names = (await fs.readdir(dir)).filter((name) => name.endsWith('.md')).sort().reverse();
  } catch {
    return '';
  }
  const notes: string[] = [];
  let size = 0;
  for (const name of names) {
    const note = (await fs.readFile(new URL(name, dir), 'utf8')).trim();
    if (!note || size + note.length > MAX_CHARS) continue;
    notes.push(note);
    size += note.length;
  }
  return notes.length ? `## Catatan dari kasus sebelumnya\nPakai ini sebagai pedoman. Data tetap harus dari tool.\n\n${notes.join('\n\n')}` : '';
}
