import { fileURLToPath } from 'node:url';
import dotenv from 'dotenv';

// Reads the bot's own .env if there is one, then the PayGrid .env two folders up (tools/discord-alert-wa -> repo root).
// With several files the first one that sets a name wins, and a name already in the environment is never overwritten.
dotenv.config({
  path: [fileURLToPath(new URL('../.env', import.meta.url)), fileURLToPath(new URL('../../../.env', import.meta.url))],
  quiet: true,
});

export const ALL_KEYS = ['DISCORD_TOKEN', 'ALERT_CHANNEL_ID', 'WAHA_URL', 'WAHA_API_KEY', 'WA_GROUP_ID'];

const toInt = (value, fallback) => {
  const n = Number.parseInt(value ?? '', 10);
  return Number.isFinite(n) && n >= 0 ? n : fallback;
};

/**
 * A WhatsApp chat id from what a person types: ids with "@" (groups) stay as they are; phone numbers lose
 * everything but digits, a local leading 0 becomes the Indonesian 62, and get the personal-chat suffix.
 */
export function toChatId(value) {
  if (value.includes('@')) {
    return value;
  }
  const digits = value.replace(/\D/g, '').replace(/^0/, '62');
  return digits ? `${digits}@c.us` : '';
}

/**
 * Reads the settings from the environment. Fails with one clear message that names the missing
 * variables (never their values), so a half-filled .env is caught at startup, not at the first alert.
 */
export function loadConfig(env = process.env, required = ALL_KEYS) {
  const missing = required.filter((key) => !String(env[key] ?? '').trim());
  if (missing.length > 0) {
    throw new Error(`Variabel .env belum diisi: ${missing.join(', ')}. Isi di .env PayGrid atau salin .env.example menjadi .env.`);
  }

  return {
    discordToken: env.DISCORD_TOKEN?.trim(),
    // One or more channel IDs, separated by commas.
    channelIds: String(env.ALERT_CHANNEL_ID ?? '').split(',').map((id) => id.trim()).filter(Boolean),
    // Optional: only messages containing at least one of these words are forwarded (case-insensitive). Empty = forward everything.
    keywords: String(env.ALERT_KEYWORDS ?? '').split(',').map((word) => word.trim().toLowerCase()).filter(Boolean),
    // Optional: client IPs of the team. Alerts are only labelled with it, never dropped. Empty = no label.
    knownIps: String(env.ALERT_KNOWN_IPS ?? '').split(',').map((ip) => ip.trim().toLowerCase()).filter(Boolean),
    wahaUrl: env.WAHA_URL?.trim().replace(/\/+$/, ''),
    wahaApiKey: env.WAHA_API_KEY?.trim(),
    wahaSession: env.WAHA_SESSION?.trim() || 'default',
    // One or more recipients separated by commas: group ids and/or phone numbers.
    waTargets: String(env.WA_GROUP_ID ?? '').split(',').map((item) => toChatId(item.trim())).filter(Boolean),
    // Retries after the first attempt, so 3 means up to 4 attempts in total.
    retries: toInt(env.SEND_RETRIES, 3),
    retryDelayMs: toInt(env.RETRY_DELAY_MS, 3000),
  };
}
