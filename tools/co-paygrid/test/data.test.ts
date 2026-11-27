import assert from 'node:assert/strict';
import { test } from 'node:test';
import { DATA_TABLES, grantStatements } from '../src/data-schema.ts';
import { runSelect } from '../src/data-tools.ts';
import { rejectNonSelect } from '../src/guard.ts';

test('no sensitive column is ever readable', () => {
  const sensitive = /password|key|token|secret|email|telegram|whatsapp|contact|account|payload|reference|rrn|qr_string|payment_url|description|metadata|note|title|whitelist|ip_/i;
  for (const [table, columns] of Object.entries(DATA_TABLES)) {
    for (const column of columns) assert.doesNotMatch(column, sensitive, `${table}.${column}`);
  }
  for (const table of ['users', 'sessions', 'password_reset_tokens', 'audit_logs', 'paygrid_settings']) {
    assert.equal(DATA_TABLES[table], undefined);
  }
});

test('only SELECT and WITH pass, one statement at a time', () => {
  assert.equal(rejectNonSelect('SELECT 1'), null);
  assert.equal(rejectNonSelect('  with t as (select 1) select * from t;\n'), null);
  for (const sql of ['UPDATE merchants SET name = 1', 'DROP TABLE agents', 'SELECT 1; DROP TABLE agents', 'selectx 1', 'SET @a = 1', '']) {
    assert.ok(rejectNonSelect(sql), sql);
  }
});

test('a refused statement never reaches the database', async () => {
  let called = false;
  const output = await runSelect(async () => { called = true; return []; }, 'DELETE FROM merchants');
  assert.equal(called, false);
  assert.match(output, /^Refused/);
});

test('a cut result says so, because a partial sum looks real', async () => {
  const rows = Array.from({ length: 201 }, (_, id) => ({ id }));
  const output = await runSelect(async () => rows, 'SELECT id FROM agents;');
  assert.match(output, /HASIL TERPOTONG/);
  assert.equal(JSON.parse(output.split('\n')[0]).length, 200);
  assert.doesNotMatch(await runSelect(async () => rows.slice(0, 200), 'SELECT id FROM agents'), /TERPOTONG/);
});

test('database errors are returned to the model with secrets removed', async () => {
  const output = await runSelect(async () => { throw new Error('denied DB_PASSWORD=hunter2'); }, 'SELECT id FROM agents');
  assert.match(output, /^Query failed/);
  assert.doesNotMatch(output, /hunter2/);
});

test('grants are column-level SELECT with a statement limit, and refuse unsafe input', () => {
  const sql = grantStatements('paygrid', 'a'.repeat(32));
  assert.match(sql, /GRANT SELECT \(id, code, name, fee_menu, is_active, created_at\) ON paygrid\.agents TO 'paygrid_analytics'@'localhost';/);
  assert.match(sql, /MAX_STATEMENT_TIME 15 MAX_USER_CONNECTIONS 2/);
  assert.doesNotMatch(sql, /ALL PRIVILEGES|INSERT|UPDATE|DELETE|FILE/);
  assert.throws(() => grantStatements('paygrid', 'short'));
  assert.throws(() => grantStatements('paygrid', `${'a'.repeat(30)}'; DROP`));
  assert.throws(() => grantStatements('pay;grid', 'a'.repeat(32)));
});
