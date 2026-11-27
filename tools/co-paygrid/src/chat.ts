export interface Turn {
  question: string;
  answer: string;
}

/**
 * The latest turns of each chat, so a follow-up like "kenapa?" makes sense. Kept in memory only: a restart
 * forgets everything, and a chat that is quiet for the whole ttl starts fresh.
 */
export function createMemory({ turns = 6, ttlMs = 60 * 60_000, now = () => Date.now() } = {}) {
  const chats = new Map<string, { at: number; turns: Turn[] }>();
  const get = (chat: string): Turn[] => {
    const kept = chats.get(chat);
    return kept && now() - kept.at <= ttlMs ? kept.turns : [];
  };

  return {
    get,
    add(chat: string, question: string, answer: string): void {
      chats.set(chat, { at: now(), turns: [...get(chat), { question, answer }].slice(-turns) });
    },
  };
}

/** The markdown a model tends to write, as WhatsApp understands it. */
export function toWhatsApp(text: string): string {
  return text
    .replace(/^#{1,6}\s+(.+)$/gm, '*$1*')
    .replace(/\*\*(.+?)\*\*/g, '*$1*')
    .replace(/^(\s*)[*-]\s+/gm, '$1• ')
    .replace(/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/g, '$1 ($2)');
}
