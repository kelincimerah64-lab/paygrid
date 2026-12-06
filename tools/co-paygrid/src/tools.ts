import { execFile } from 'node:child_process';
import { promises as fs } from 'node:fs';
import path from 'node:path';
import { promisify } from 'node:util';
import { createSdkMcpServer, tool } from '@anthropic-ai/claude-agent-sdk';
import { z } from 'zod';
import { alertBotReport } from './alert-bot.ts';
import { healthReport } from './health.ts';
import { maskPersonal, redact, resolveReadablePath, SEARCH_ROOTS } from './guard.ts';
import { AGENT_FEE_PREFIX, agentFee, paygridReport, TOP_MERCHANTS_PREFIX, topMerchants } from './report.ts';
import { TOP_AGENTS_PREFIX, topAgents } from './top-agents.ts';
import { findTransaction } from './transaction.ts';
import { withdrawalCheck, withdrawalProblems } from './withdrawals.ts';
import type { Proposal } from './requests.ts';

const run = promisify(execFile);
const TOP_MERCHANTS_TOOL = 'top_merchants';
const AGENT_FEE_TOOL = 'agent_fee';
const TOP_AGENTS_TOOL = 'top_agents';

/** Tools whose text is already the finished answer, and how that text starts. The agent loop sends it on as it is. */
export const FINAL_ANSWER_TOOLS: Record<string, string> = {
  [TOP_MERCHANTS_TOOL]: TOP_MERCHANTS_PREFIX,
  [AGENT_FEE_TOOL]: AGENT_FEE_PREFIX,
  [TOP_AGENTS_TOOL]: TOP_AGENTS_PREFIX,
};

const text = (value: string) => ({ content: [{ type: 'text' as const, text: redact(value) }] });
const MAX_SEARCH_HITS = 50;
const MAX_FILE_BYTES = 512 * 1024;

/**
 * Read-only tools for stage 1. Each one reads a fixed thing in the PayGrid folder and redacts
 * the output; none writes a file, changes the database or calls an API that changes state.
 */
export function paygridToolList(paygridDir: string, onProposal?: (proposal: Proposal) => void, phpBin = process.env.PHP_BIN || 'php') {
  const artisan = async (args: string[]) => {
    const { stdout } = await run(phpBin, ['artisan', ...args], { cwd: paygridDir, timeout: 30_000, maxBuffer: 2 * 1024 * 1024 });
    return stdout;
  };

  const readCode = tool(
    'read_code',
    'Read a source file of the PayGrid app (app, bootstrap, config, database, docs, resources, routes, tests). Path is relative to the app root. .env, keys, storage and vendor are not readable.',
    {
      path: z.string().describe('Relative path, e.g. app/Services/BotTele/SupportFlow.php'),
      start_line: z.number().int().min(1).optional(),
      max_lines: z.number().int().min(1).max(400).optional(),
    },
    async ({ path: requested, start_line = 1, max_lines = 200 }) => {
      const file = resolveReadablePath(paygridDir, requested);
      if (!file) {
        return text(`Refused: ${requested} is outside the readable folders or is a secret file.`);
      }
      const lines = (await fs.readFile(file, 'utf8')).split('\n');
      const slice = lines.slice(start_line - 1, start_line - 1 + max_lines);
      return text(`${requested} (lines ${start_line}-${start_line + slice.length - 1} of ${lines.length})\n` +
        slice.map((line, i) => `${start_line + i}: ${line}`).join('\n'));
    },
    { annotations: { readOnlyHint: true } },
  );

  const searchCode = tool(
    'search_code',
    'Search the PayGrid source for a regular expression (case-insensitive). Returns up to 50 matching lines with file and line number.',
    {
      pattern: z.string().min(2),
      dir: z.string().optional().describe('Limit to one folder, e.g. app/Services/BotTele'),
    },
    async ({ pattern, dir }) => {
      let regex: RegExp;
      try {
        regex = new RegExp(pattern, 'i');
      } catch {
        return text(`Invalid regular expression: ${pattern}`);
      }
      const roots = dir ? [dir] : SEARCH_ROOTS;
      const hits: string[] = [];
      for (const root of roots) {
        const start = resolveReadablePath(paygridDir, root);
        if (start && (await fs.stat(start).catch(() => null))) {
          await walk(start, async (file) => {
            const relative = path.relative(paygridDir, file).split(path.sep).join('/');
            if (hits.length >= MAX_SEARCH_HITS || !resolveReadablePath(paygridDir, relative)) return;
            const stat = await fs.stat(file);
            if (stat.size > MAX_FILE_BYTES) return;
            (await fs.readFile(file, 'utf8')).split('\n').forEach((line, i) => {
              if (hits.length < MAX_SEARCH_HITS && regex.test(line)) hits.push(`${relative}:${i + 1}: ${line.trim()}`);
            });
          });
        }
      }
      return text(hits.length ? hits.join('\n') : 'No matches.');
    },
    { annotations: { readOnlyHint: true } },
  );

  const getLogs = tool(
    'get_logs',
    'Recent lines of storage/logs/laravel.log (UTC timestamps) of the whole app, web and bot. Without a filter it returns ERROR lines; pass a word such as "bottele" to filter by it. Secrets are redacted.',
    {
      contains: z.string().optional().describe('Case-insensitive filter, default "ERROR"'),
      lines: z.number().int().min(1).max(200).optional(),
    },
    async ({ contains = 'ERROR', lines = 50 }) => {
      const logFile = path.join(paygridDir, 'storage', 'logs', 'laravel.log');
      const handle = await fs.open(logFile, 'r');
      try {
        const { size } = await handle.stat();
        const length = Math.min(size, 4 * 1024 * 1024);
        const buffer = Buffer.alloc(length);
        await handle.read(buffer, 0, length, size - length);
        const needle = contains.toLowerCase();
        const matching = buffer.toString('utf8').split('\n').filter((line) => line.toLowerCase().includes(needle));
        return text(matching.length ? maskPersonal(matching.slice(-lines).join('\n')) : `No log lines containing "${contains}" in the last 4 MB.`);
      } finally {
        await handle.close();
      }
    },
    { annotations: { readOnlyHint: true } },
  );

  const getBotStatus = tool(
    'get_bot_status',
    'Health of the Telegram support bot: scheduled bottele jobs, Telegram webhook state, and ticket/attendance counts from the bot database.',
    {},
    async () => {
      const parts: string[] = [];

      try {
        const schedule = (await artisan(['schedule:list'])).split('\n').filter((line) => line.includes('bottele'));
        parts.push(`Scheduler (bottele):\n${schedule.length ? schedule.join('\n') : 'NONE scheduled'}`);
      } catch (error) {
        parts.push(`Scheduler: could not read (${(error as Error).message})`);
      }

      try {
        // The token is read here and used only for this request; it never goes into the output.
        const env = await fs.readFile(path.join(paygridDir, '.env'), 'utf8');
        const token = env.match(/^BOTTELE_TELEGRAM_BOT_TOKEN=(.*)$/m)?.[1]?.trim().replace(/^"|"$/g, '');
        if (!token) {
          parts.push('Telegram webhook: BOTTELE_TELEGRAM_BOT_TOKEN is empty');
        } else {
          const response = await fetch(`https://api.telegram.org/bot${token}/getWebhookInfo`, { signal: AbortSignal.timeout(10_000) });
          const info = ((await response.json()) as { result?: Record<string, unknown> }).result ?? {};
          parts.push('Telegram webhook: ' + JSON.stringify({
            url: info.url,
            pending_update_count: info.pending_update_count,
            last_error_date: info.last_error_date,
            last_error_message: info.last_error_message,
          }));
        }
      } catch (error) {
        // On the server the app .env is hidden from this service. The server watch may read it, so it reports the webhook instead.
        const seen = await fs.readFile(process.env.WATCH_STATUS_FILE ?? '', 'utf8').then((raw) => JSON.parse(raw) as { updatedAt?: string; webhook?: unknown }, () => null);
        parts.push(seen?.webhook
          ? `Telegram webhook (dari pemantau server, ${seen.updatedAt}): ${JSON.stringify(seen.webhook)}`
          : `Telegram webhook: could not check (${(error as Error).message})`);
      }

      try {
        const php = [
          '$t = App\\Models\\BotTicket::query();',
          '$today = App\\Services\\BotTele\\BotTime::now()->format("Y-m-d");',
          'echo json_encode([',
          '"tickets_today_by_status" => (clone $t)->where("created_at", ">=", $today)->selectRaw("status, count(*) n")->groupBy("status")->pluck("n", "status"),',
          '"open_not_taken" => (clone $t)->where("status", "OPEN")->whereNull("assigned_user_id")->count(),',
          '"waiting_approval" => (clone $t)->where("status", "WAITING_APPROVAL")->count(),',
          '"technicians_hadir" => App\\Models\\BotAttendance::where("status", "HADIR")->count(),',
          ']);',
        ].join(' ');
        parts.push(`Bot database: ${(await artisan(['tinker', `--execute=${php}`])).trim()}`);
      } catch (error) {
        parts.push(`Bot database: could not read (${(error as Error).message})`);
      }

      return text(parts.join('\n\n'));
    },
    { annotations: { readOnlyHint: true, openWorldHint: true } },
  );

  const getAlertBotStatus = tool(
    'get_alert_bot_status',
    'The Discord to WhatsApp security alert bot: whether it is running, which channels it watches, how many alerts it sent, failed or skipped, the latest alert titles, and its WhatsApp session state.',
    {},
    async () => text(maskPersonal(await alertBotReport())),
    { annotations: { readOnlyHint: true, openWorldHint: true } },
  );

  const checkHealth = tool(
    'check_health',
    'Is the PayGrid web, the mobile pages and the Telegram bot up? One GET per configured address (status and speed), plus what the server watch last saw: database connections, stuck scheduled jobs, the Telegram webhook backlog, the alert bot and the free disk space of the server. Use for "apakah web/mobile/bot normal?" and for "disk server sisa berapa?".',
    {},
    async () => text(await healthReport()),
    { annotations: { readOnlyHint: true, openWorldHint: true } },
  );

  const getPaygridReport = tool(
    'get_paygrid_report',
    'Totals from the live PayGrid database for a period in WIB: merchants, top-ups by status and gateway (count and amount), withdrawals, support tickets, gateway balances, the top 10 merchants by volume, agents and users by role, and the total fee (top-ups and withdrawals), also per merchant when filtered by merchant or agent. No customer data. Without dates it covers today.',
    {
      from: z.string().optional().describe('First day, YYYY-MM-DD in WIB'),
      to: z.string().optional().describe('Last day, YYYY-MM-DD in WIB. At most 92 days after "from".'),
      merchant: z.string().optional().describe('Limit to merchants whose name contains this, e.g. "Agent 5758"'),
      agent: z.string().optional().describe('Limit to the merchants of the agent (agen) whose name or code contains this, e.g. "EPC". Use this, not merchant, when the question says "agen".'),
    },
    async (input) => text(await paygridReport(input)),
    { annotations: { readOnlyHint: true, openWorldHint: true } },
  );

  const getTopMerchants = tool(
    TOP_MERCHANTS_TOOL,
    'The top 10 MERCHANTS (toko, single stores; for agents use top_agents) from the live database, as a finished list for the chat. Use for "toko/merchant terbanyak", "teratas", "paling ramai", "siapa transaksi terbanyak". by "jumlah" = most successful top-ups, by "nominal" = biggest amount. Without dates it covers today in WIB. Send its text as the answer, unchanged.',
    {
      by: z.enum(['jumlah', 'nominal']).describe('"jumlah" for most transactions, "nominal" for biggest amount. Use "jumlah" when unclear.'),
      from: z.string().optional().describe('First day, YYYY-MM-DD in WIB'),
      to: z.string().optional().describe('Last day, YYYY-MM-DD in WIB. At most 92 days after "from".'),
    },
    async ({ by, ...period }) => text(await topMerchants(by, period)),
    { annotations: { readOnlyHint: true, openWorldHint: true } },
  );

  const getTopAgents = tool(
    TOP_AGENTS_TOOL,
    'The top 10 AGENTS (agen, each with all its merchants together) from the live database, as a finished list for the chat. Use for "agen teratas", "agen mana yang paling banyak/top". For single stores use top_merchants. by "jumlah" = most successful top-ups, by "nominal" = biggest amount. Without dates it covers today in WIB. Send its text as the answer, unchanged.',
    {
      by: z.enum(['jumlah', 'nominal']).describe('"jumlah" for most transactions, "nominal" for biggest amount. Use "nominal" when unclear.'),
      from: z.string().optional().describe('First day, YYYY-MM-DD in WIB'),
      to: z.string().optional().describe('Last day, YYYY-MM-DD in WIB. At most 92 days after "from".'),
    },
    async ({ by, ...period }) => text(await topAgents(by, period)),
    { annotations: { readOnlyHint: true, openWorldHint: true } },
  );

  const getAgentFee = tool(
    AGENT_FEE_TOOL,
    'The fee of one agent (agen) over a period, as a finished text for the chat: fee from successful top-ups, fee from completed withdrawals, and the top-up fee merchant by merchant. Use for "fee agen X", "total fee agen X bulan November". Send its text as the answer, unchanged. Dates are in WIB; without dates it covers today.',
    {
      agent: z.string().min(2).describe('Agent name or code, e.g. "EPC"'),
      from: z.string().optional().describe('First day, YYYY-MM-DD in WIB'),
      to: z.string().optional().describe('Last day, YYYY-MM-DD in WIB. At most 92 days after "from".'),
    },
    async (input) => text(await agentFee(input)),
    { annotations: { readOnlyHint: true, openWorldHint: true } },
  );

  const checkMerchantWithdrawals = tool(
    'check_merchant_withdrawals',
    "Why one merchant's withdrawals fail, from the live database: counts by status, the biggest groups of failures (amount, bank, how many different destinations, time range, retry interval, time to fail, requesting IP, one example ID, past success to the same destination) and what is still pending. No account numbers or owner names. Without dates it covers the last 7 days.",
    {
      merchant: z.string().describe('Merchant name, e.g. "LIGAPROFIT"'),
      from: z.string().optional().describe('First day, YYYY-MM-DD in WIB'),
      to: z.string().optional().describe('Last day, YYYY-MM-DD in WIB. At most 92 days after "from".'),
    },
    async (input) => text(await withdrawalCheck(input)),
    { annotations: { readOnlyHint: true, openWorldHint: true } },
  );

  const findWithdrawalProblems = tool(
    'find_withdrawal_problems',
    'Looks across ALL merchants for withdrawal problems, from the live database: 20 or more failures to the same destination, merchants where most withdrawals fail, and withdrawals pending for over an hour. Use when asked whether anything is wrong or odd. Without dates it covers yesterday and today.',
    {
      from: z.string().optional().describe('First day, YYYY-MM-DD in WIB'),
      to: z.string().optional().describe('Last day, YYYY-MM-DD in WIB'),
    },
    async (input) => text(await withdrawalProblems(input)),
    { annotations: { readOnlyHint: true, openWorldHint: true } },
  );

  const lookupTransaction = tool(
    'find_transaction',
    'One top-up or withdrawal from the live database by its gateway id, reference (e.g. "WD-..."), or RRN. The first part of a gateway id or reference is enough. Shows merchant, status, amounts and times. No customer or bank account data.',
    { id: z.string().describe('The id or reference exactly as the sender wrote it') },
    async (input) => text(await findTransaction(input)),
    { annotations: { readOnlyHint: true, openWorldHint: true } },
  );

  // Only offered while investigating: the agent cannot change anything itself, it files a proposal
  // that goes to the owner for approval.
  const proposeAction = tool(
    'propose_action',
    'File a proposal for an action that changes something on the server (fix code, run a command, restart, re-sync). It is sent to the owner for approval; nothing runs until they approve. Call it at most once, after investigating.',
    {
      summary: z.string().describe('One line: the problem found, in plain Indonesian'),
      plan: z.string().describe('Numbered, concrete steps: files to change, commands to run, how to check it worked'),
      risk: z.string().describe('What could go wrong and how to undo it'),
    },
    async (proposal) => {
      onProposal?.(proposal);
      return text('Proposal filed. Tell the requester it is waiting for the owner\'s approval. Do not attempt the change yourself.');
    },
  );

  const readers = [readCode, searchCode, getLogs, getBotStatus, getAlertBotStatus, checkHealth, getPaygridReport, getTopMerchants, getTopAgents, getAgentFee, checkMerchantWithdrawals, findWithdrawalProblems, lookupTransaction];
  return onProposal ? [...readers, proposeAction] : readers;
}

/** The same tools as an in-process MCP server, for the Claude agent. */
export function paygridTools(paygridDir: string, onProposal?: (proposal: Proposal) => void) {
  return createSdkMcpServer({ name: 'paygrid', version: '0.2.0', tools: paygridToolList(paygridDir, onProposal) });
}

async function walk(dir: string, visit: (file: string) => Promise<void>): Promise<void> {
  if ((await fs.stat(dir)).isFile()) {
    await visit(dir);
    return;
  }
  for (const entry of await fs.readdir(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) {
      await walk(full, visit);
    } else if (entry.isFile()) {
      await visit(full);
    }
  }
}
