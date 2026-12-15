// Every setting comes from the environment (see .env.example). Nothing secret lives in code.

import { parseTimes } from './reminder.ts';

export type Role = 'pemilik' | 'atasan' | 'anggota';

export interface Member {
  name: string;
  role: Role;
}

function required(name: string): string {
  const value = process.env[name]?.trim();
  if (!value) {
    throw new Error(`Missing environment variable ${name}`);
  }
  return value;
}

/** "628111:Farrel:pemilik,628222:Koh:atasan" -> phone number => member. Unknown numbers are not answered. */
export function parseMembers(raw: string): Map<string, Member> {
  const members = new Map<string, Member>();
  for (const entry of raw.split(',')) {
    const [phone, name, role] = entry.split(':').map((part) => part.trim());
    if (phone && name && (role === 'pemilik' || role === 'atasan' || role === 'anggota')) {
      members.set(phone.replace(/\D/g, ''), { name, role });
    }
  }
  return members;
}

export function loadConfig() {
  const geminiKey = process.env.GEMINI_API_KEY?.trim();
  const llmBaseUrl = process.env.LLM_BASE_URL?.trim();
  return {
    paygridDir: required('PAYGRID_DIR'),
    // Set on a developer machine, so answers say they come from a local copy.
    localTest: process.env.LOCAL_TEST === 'true',
    waha: {
      url: required('WAHA_URL').replace(/\/+$/, ''),
      apiKey: required('WAHA_API_KEY'),
      session: process.env.WAHA_SESSION?.trim() || 'co-paygrid',
    },
    // A self-hosted OpenAI-compatible server (Ollama). Blank LLM_BASE_URL switches it off, which is the rollback to Gemini or Claude.
    llm: llmBaseUrl ? { baseUrl: llmBaseUrl.replace(/\/+$/, ''), apiKey: required('LLM_API_KEY'), model: required('LLM_MODEL') } : null,
    // Without LLM_BASE_URL, a Gemini key makes the bot answer through Gemini; without one it uses the Claude agent.
    gemini: geminiKey ? { apiKey: geminiKey, model: process.env.GEMINI_MODEL?.trim() || 'gemini-flash-lite-latest' } : null,
    // Group and members may stay empty until the number is linked: the bot then prints the group ids.
    co: { groupId: process.env.WA_GROUP_ID?.trim() ?? '', members: parseMembers(process.env.MEMBERS ?? '') },
    // Groups (one or more ids, comma-separated) where balance reports are read and sent to the PayGrid website. The bot never writes in them. Off unless all three are set.
    saldo: process.env.SALDO_GROUP_ID?.trim() && process.env.PAYGRID_URL?.trim() && process.env.SALDO_REPORT_TOKEN?.trim()
      ? { groupIds: process.env.SALDO_GROUP_ID.split(',').map((id) => id.trim()).filter(Boolean), url: process.env.PAYGRID_URL.trim().replace(/\/+$/, ''), token: process.env.SALDO_REPORT_TOKEN.trim() }
      : null,
    // Times of day (WIB, comma-separated) when one reminder is written into the balance groups, and its text. Off while SALDO_REMINDER_TIMES is empty.
    saldoReminder: {
      times: parseTimes(process.env.SALDO_REMINDER_TIMES),
      text: process.env.SALDO_REMINDER_TEXT?.trim() || 'Pengingat: shift berakhir 5 menit lagi. Mohon isi laporan saldo sebelum serah terima.',
    },
    // The daily summary of the Telegram group chats, written by the local model and sent to private chats (numbers with country code, comma-separated) at DIGEST_TIME (WIB).
    // Needs the balance settings (the same website address and token) and LLM_BASE_URL. Off while DIGEST_TO or DIGEST_TIME is empty.
    digest: process.env.DIGEST_TO?.trim() && parseTimes(process.env.DIGEST_TIME).length === 1
      ? {
          to: process.env.DIGEST_TO.split(',').map((phone) => phone.replace(/\D/g, '')).filter(Boolean),
          time: parseTimes(process.env.DIGEST_TIME)[0],
          // A different model for the summary (the small chat model is too slow for the long text), when DIGEST_LLM_BASE_URL is set.
          llm: process.env.DIGEST_LLM_BASE_URL?.trim()
            ? { baseUrl: process.env.DIGEST_LLM_BASE_URL.trim().replace(/\/+$/, ''), apiKey: required('DIGEST_LLM_API_KEY'), model: required('DIGEST_LLM_MODEL') }
            : null,
        }
      : null,
    // Messages pushed by WAHA through the PayGrid website, on this machine's own port. Off unless both are set; polling still runs.
    webhook: process.env.WEBHOOK_PORT?.trim() && process.env.WEBHOOK_HMAC_KEY?.trim()
      ? { port: Number(process.env.WEBHOOK_PORT), key: process.env.WEBHOOK_HMAC_KEY.trim() }
      : null,
    model: process.env.AGENT_MODEL?.trim() || 'claude-opus-5-5',
    maxBudgetUsd: Number(process.env.MAX_BUDGET_USD ?? 1),
    maxExecuteBudgetUsd: Number(process.env.MAX_EXECUTE_BUDGET_USD ?? 5),
    stateFile: process.env.STATE_FILE?.trim() || './state.json',
    // True lets owners approve the fixed actions (restart the alert bot) from a private chat.
    approvalsEnabled: process.env.APPROVALS_ENABLED === 'true',
    requestsFile: process.env.REQUESTS_FILE?.trim() || './requests.json',
    featuresFile: process.env.FEATURES_FILE?.trim() || './features.json',
  };
}

export type Config = ReturnType<typeof loadConfig>;
