import { readFileSync, writeFileSync } from 'node:fs';

const KEEP = 20;

/**
 * A small status file other tools read: is the bot alive, and what did it do lately. It holds alert titles
 * only, never the alert body, and long numbers are removed from error texts.
 */
export function createStatus(file, now = () => new Date()) {
  let saved = {};
  try {
    saved = JSON.parse(readFileSync(file, 'utf8'));
  } catch {
    // No file yet, or a broken one: start counting again.
  }
  const state = {
    countingSince: saved.countingSince ?? now().toISOString(),
    startedAt: now().toISOString(),
    connected: false,
    channels: [],
    sent: saved.sent ?? 0,
    failed: saved.failed ?? 0,
    skipped: saved.skipped ?? 0,
    recent: saved.recent ?? [],
  };

  const save = () => {
    state.updatedAt = now().toISOString();
    try {
      writeFileSync(file, JSON.stringify(state, null, 2));
    } catch (error) {
      console.error(`File status tidak tersimpan: ${error.message}`);
    }
  };

  return {
    heartbeat(connected, channels = state.channels) {
      Object.assign(state, { connected, channels });
      save();
    },
    record({ result, title, channel, error }) {
      state[result] += 1;
      // Skipped messages come by the thousand: only counted, and written with the next heartbeat or alert.
      if (result === 'skipped') return;
      const entry = { at: now().toISOString(), result, channel, title };
      if (error) entry.error = error.replace(/\d{6,}/g, '…');
      state.recent = [...state.recent, entry].slice(-KEEP);
      save();
    },
  };
}
