import assert from 'node:assert/strict';
import { mkdtemp, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { test } from 'node:test';
import { loadKnowledge } from '../src/knowledge.ts';

const folder = async () => {
  const dir = await mkdtemp(path.join(tmpdir(), 'co-knowledge-'));
  return { dir, url: pathToFileURL(dir + path.sep) };
};

test('notes are read from the .md files, other files and a missing folder give nothing', async () => {
  const { dir, url } = await folder();
  await writeFile(path.join(dir, 'a.md'), 'Catatan A');
  await writeFile(path.join(dir, 'b.txt'), 'bukan markdown');

  const section = await loadKnowledge(url);

  assert.match(section, /Catatan dari kasus sebelumnya/);
  assert.match(section, /Catatan A/);
  assert.ok(!section.includes('bukan markdown'));
  assert.equal(await loadKnowledge(pathToFileURL(path.join(dir, 'tidak-ada') + path.sep)), '');
});

test('the newest notes win when the total is too long', async () => {
  const { dir, url } = await folder();
  await writeFile(path.join(dir, '2026-01-01-lama.md'), 'LAMA ' + 'x'.repeat(4000));
  await writeFile(path.join(dir, '2026-12-01-baru.md'), 'BARU ' + 'y'.repeat(4000));

  const section = await loadKnowledge(url);

  assert.match(section, /BARU/);
  assert.ok(!section.includes('LAMA'));
});
