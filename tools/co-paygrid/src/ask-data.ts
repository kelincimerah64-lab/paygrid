// Ask Data PayGrid from a terminal: npm run ask:data -- "volume minggu ini per gateway?"
import { analyze } from './agent.ts';
import { mariaDbRunner } from './data-tools.ts';

const question = process.argv.slice(2).join(' ').trim();
const password = process.env.ANALYTICS_DB_PASSWORD;
if (!question || !password) {
  console.error('Usage: npm run ask:data -- "pertanyaan" (ANALYTICS_DB_PASSWORD must be set)');
  process.exit(1);
}

const reply = await analyze(
  { model: process.env.AGENT_MODEL?.trim() || 'claude-opus-5-5', maxBudgetUsd: Number(process.env.MAX_BUDGET_USD ?? 1) },
  { name: process.env.ASK_AS ?? 'Farrel', role: 'pemilik' },
  question,
  mariaDbRunner({
    host: process.env.ANALYTICS_DB_HOST ?? '127.0.0.1',
    port: Number(process.env.ANALYTICS_DB_PORT ?? 3306),
    database: process.env.ANALYTICS_DB_NAME ?? 'paygrid',
    user: process.env.ANALYTICS_DB_USER ?? 'paygrid_analytics',
    password,
  }),
);

console.log('\n' + reply.text);
console.log(`\nok=${reply.ok} biaya=$${reply.costUsd?.toFixed(4) ?? '?'}`);
