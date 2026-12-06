// Try the agent from a terminal, without WhatsApp: npm run ask -- "pertanyaan"
// Only the investigate step runs (read-only); a proposal is printed, never executed.
import { investigate } from './agent.ts';
import type { Config } from './config.ts';
import { investigateGemini } from './gemini.ts';
import { investigateLlm } from './llm.ts';

const question = process.argv.slice(2).join(' ').trim();
if (!question) {
  console.error('Usage: npm run ask -- "pertanyaan"');
  process.exit(1);
}

const config = {
  paygridDir: process.env.PAYGRID_DIR ?? '../..',
  model: process.env.AGENT_MODEL?.trim() || 'claude-opus-5-5',
  maxBudgetUsd: Number(process.env.MAX_BUDGET_USD ?? 1),
} as Config;

const member = { name: process.env.ASK_AS ?? 'Farrel', role: 'pemilik' as const };
const apiKey = process.env.GEMINI_API_KEY?.trim();
const llmBaseUrl = process.env.LLM_BASE_URL?.trim();
const reply = llmBaseUrl
  ? await investigateLlm({ llm: { baseUrl: llmBaseUrl.replace(/\/+$/, ''), apiKey: process.env.LLM_API_KEY?.trim() ?? '', model: process.env.LLM_MODEL?.trim() ?? '' }, paygridDir: config.paygridDir, localTest: process.env.LOCAL_TEST === 'true' }, member, question)
  : apiKey
  ? await investigateGemini({ gemini: { apiKey, model: process.env.GEMINI_MODEL?.trim() || 'gemini-flash-lite-latest' }, paygridDir: config.paygridDir, localTest: process.env.LOCAL_TEST === 'true' }, member, question)
  : await investigate(config, member, question);

console.log('\n--- Balasan di grup ---\n' + reply.text);
if (reply.proposal) {
  console.log('\n--- Usulan ke pemilik (TIDAK dijalankan) ---');
  console.log(`Ringkasan: ${reply.proposal.summary}\nRencana:\n${reply.proposal.plan}\nRisiko: ${reply.proposal.risk}`);
}
console.log(`\nok=${reply.ok} biaya=$${reply.costUsd?.toFixed(4) ?? '?'}`);
