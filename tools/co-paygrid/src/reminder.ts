// A timed reminder written into the balance groups. It is the only thing the bot ever writes there:
// nobody is answered, mentioned or messaged privately.

const WIB = 'Asia/Jakarta';

/** "07:55, 14:55 ,x,25:99" -> ['07:55', '14:55']. Anything that is not a time of day is dropped. */
export function parseTimes(raw: string | undefined): string[] {
  return (raw ?? '').split(',').map((part) => part.trim()).filter((part) => /^([01]\d|2[0-3]):[0-5]\d$/.test(part));
}

/** The date and time of day (WIB) of `now`, as "2026-12-12 14:55". */
function wib(now: Date): string {
  return `${now.toLocaleDateString('sv-SE', { timeZone: WIB })} ${now.toLocaleTimeString('sv-SE', { timeZone: WIB, hour: '2-digit', minute: '2-digit', hour12: false })}`;
}

interface ReminderSettings {
  times: string[];
  /** The message, or a function that writes it at the moment it is due (the daily summary). */
  text: string | (() => Promise<string>);
  groupIds: string[];
  send: (chat: string, text: string) => Promise<void>;
}

/**
 * Returns a function to call every few seconds: in the minute of a set time it sends the text to every group once.
 * What was sent is kept in memory only; a restart inside that same minute could send it a second time.
 */
export function reminders({ times, text, groupIds, send }: ReminderSettings, now: () => Date = () => new Date()) {
  const sent = new Set<string>();
  return async (): Promise<void> => {
    const stamp = wib(now());
    if (!times.includes(stamp.slice(11))) return;
    // A written text (the daily summary) is made once for all receivers, and a failure is the same failure for each.
    let body: Promise<string> | undefined;
    for (const group of groupIds) {
      const key = `${stamp}|${group}`;
      if (sent.has(key)) continue;
      sent.add(key);
      try {
        body ??= typeof text === 'string' ? Promise.resolve(text) : text();
        await send(group, await body);
        console.log(`[reminder] ${stamp} sent to ${group}`);
      } catch (error) {
        // Not retried: a late reminder is worse than a missing one.
        console.error(`[reminder] ${stamp} not sent to ${group}:`, (error as Error).message);
      }
    }
    // Only today's keys can still matter.
    for (const key of sent) if (!key.startsWith(stamp.slice(0, 10))) sent.delete(key);
  };
}
