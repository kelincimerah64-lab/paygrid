import type { Config } from './config.ts';
import { bareId, readWahaMessage, type IncomingMessage, type WahaMessage } from './whatsapp.ts';

/** The few WAHA calls the bot needs, for one session. */
export function wahaClient(config: Config['waha'], fetchFn: typeof fetch = fetch) {
  const session = encodeURIComponent(config.session);
  const phones = new Map<string, string>();

  async function call<T>(path: string, body?: unknown): Promise<T> {
    const response = await fetchFn(config.url + path, {
      method: body ? 'POST' : 'GET',
      headers: { 'X-Api-Key': config.apiKey, 'Content-Type': 'application/json' },
      body: body ? JSON.stringify(body) : undefined,
      signal: AbortSignal.timeout(20_000),
    });
    if (!response.ok) throw new Error(`WAHA ${path.split('?')[0]} answered ${response.status}`);
    return (await response.json()) as T;
  }

  /** The phone number behind a chat id, or '' when WhatsApp only gives a lid WAHA cannot resolve. */
  async function toPhone(jid: string): Promise<string> {
    if (/@(c\.us|s\.whatsapp\.net)$/.test(jid)) return bareId(jid);
    if (!jid.endsWith('@lid')) return '';
    const known = phones.get(jid);
    if (known) return known;
    const found = await call<{ pn?: string }>(`/api/${session}/lids/${encodeURIComponent(jid)}`).catch(() => null);
    if (!found?.pn) return '';
    phones.set(jid, bareId(found.pn));
    return bareId(found.pn);
  }

  return {
    toPhone,
    /** The ids a mention of the bot may use: its phone number and, when known, its lid. */
    async botIds(): Promise<string[]> {
      const info = await call<{ status: string; me?: { id?: string; lid?: string } }>(`/api/sessions/${session}`);
      if (info.status !== 'WORKING' || !info.me?.id) throw new Error(`WhatsApp session ${config.session} is ${info.status}`);
      const phone = bareId(info.me.id);
      const lid = info.me.lid ?? (await call<{ lid?: string }>(`/api/${session}/lids/pn/${phone}`).catch(() => null))?.lid;
      return lid ? [phone, bareId(lid)] : [phone];
    },
    messages: (chat: string) =>
      call<WahaMessage[]>(`/api/${session}/chats/${encodeURIComponent(chat)}/messages?limit=30&downloadMedia=false`),
    async groups(): Promise<Array<{ id: string; name: string }>> {
      const raw = await call<Record<string, any>>(`/api/${session}/groups`);
      return Object.values(raw).map((g) => ({
        id: g.id?._serialized ?? g.id ?? '',
        name: g.subject ?? g.name ?? g.groupMetadata?.subject ?? '',
      }));
    },
    async send(chat: string, text: string): Promise<void> {
      await call('/api/sendText', { session: config.session, chatId: chat, text });
    },
  };
}

/**
 * Returns one polling pass over the group: new messages from other people go to onMessage, oldest first.
 * Messages from before the bot started are ignored.
 *
 * ponytail: polling, because a laptop has no public address for a webhook; switch to WAHA webhooks on a server.
 */
export function groupPoller(
  client: Pick<ReturnType<typeof wahaClient>, 'messages' | 'toPhone'>,
  chat: string,
  onMessage: (message: IncomingMessage) => void,
  startedAt = Date.now(),
) {
  const since = Math.floor(startedAt / 1000);
  const seen = new Set<string>();

  return async (): Promise<void> => {
    const batch = await client.messages(chat);
    for (const raw of [...batch].sort((a, b) => a.timestamp - b.timestamp)) {
      if (raw.fromMe || !raw.id || !raw.body || raw.timestamp < since || seen.has(raw.id)) continue;
      const message = await readWahaMessage(raw, chat, client.toPhone);
      seen.add(raw.id);
      // A Set keeps insertion order, so this drops the oldest id.
      if (seen.size > 1000) seen.delete(seen.values().next().value!);
      onMessage(message);
    }
  };
}
