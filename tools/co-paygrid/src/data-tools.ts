import { createSdkMcpServer, tool } from '@anthropic-ai/claude-agent-sdk';
import mysql from 'mysql2/promise';
import { z } from 'zod';
import { rejectNonSelect, redact } from './guard.ts';

const MAX_ROWS = 200;

export type RunQuery = (sql: string) => Promise<Record<string, unknown>[]>;

export interface DataDb {
  host: string;
  port: number;
  database: string;
  user: string;
  password: string;
}

/** Opens one connection per query, so a long-lived process holds nothing open between questions. */
export function mariaDbRunner(db: DataDb): RunQuery {
  return async (sql) => {
    const connection = await mysql.createConnection({ ...db, connectTimeout: 10_000, timezone: 'Z', dateStrings: true });
    try {
      const [rows] = await connection.query({ sql, timeout: 20_000 });
      return rows as Record<string, unknown>[];
    } finally {
      await connection.end();
    }
  };
}

/** The text the model sees for one query. A cut result says so, because a partial sum looks like a real one. */
export async function runSelect(runQuery: RunQuery, sql: string): Promise<string> {
  const refusal = rejectNonSelect(sql);
  if (refusal) return `Refused: ${refusal}`;

  try {
    const rows = await runQuery(sql.trim().replace(/;$/, ''));
    const note = rows.length > MAX_ROWS
      ? `\nHASIL TERPOTONG: hanya ${MAX_ROWS} baris pertama dari ${rows.length}. Jangan menjumlahkan dari baris ini; pakai SUM/GROUP BY di query.`
      : '';
    return redact(JSON.stringify(rows.slice(0, MAX_ROWS))) + note;
  } catch (error) {
    return `Query failed: ${redact((error as Error).message)}`;
  }
}

export function dataTools(runQuery: RunQuery) {
  const queryData = tool(
    'query_data',
    `Run one read-only SELECT against the PayGrid analytics columns and get JSON rows (at most ${MAX_ROWS}). Stops after 15 seconds.`,
    { sql: z.string().min(8).max(4000).describe('One SELECT or WITH statement. List columns explicitly and aggregate in SQL.') },
    async ({ sql }) => ({ content: [{ type: 'text' as const, text: await runSelect(runQuery, sql) }] }),
    { annotations: { readOnlyHint: true } },
  );

  return createSdkMcpServer({ name: 'paygrid_data', version: '0.1.0', tools: [queryData] });
}
