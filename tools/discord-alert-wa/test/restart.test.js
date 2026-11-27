import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { restartRequested } from '../src/restart.js';

const file = path.join(mkdtempSync(path.join(tmpdir(), 'alert-restart-')), 'restart-request.json');
const startedAt = new Date('2026-11-27T05:00:00Z');

test('only a request made after this process started asks for a restart', () => {
  assert.equal(restartRequested(file, startedAt), false);

  writeFileSync(file, JSON.stringify({ requestedAt: '2026-11-27T04:59:59Z' }));
  assert.equal(restartRequested(file, startedAt), false);

  writeFileSync(file, JSON.stringify({ requestedAt: '2026-11-27T05:00:01Z' }));
  assert.equal(restartRequested(file, startedAt), true);

  writeFileSync(file, 'rusak');
  assert.equal(restartRequested(file, startedAt), false);
});
