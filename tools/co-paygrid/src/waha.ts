import type { Config } from './config.ts';
import { bareId, isImage, readWahaMessage, type DownloadedImage, type IncomingMessage, type WahaMessage } from './whatsapp.ts';

/** A picture over this is not read: it would only slow the small model down. */
const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
const IMAGE_TYPES = /^image\/(jpeg|png|webp)$/;

export interface ChatOverview {
  id: string | { _serialized?: string };
  lastMessage?: WahaMessage | null;
}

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

  /** The phone number behind a chat id, or '' when WhatsApp only gives a lid that cannot be resolved. */
  async function toPhone(jid: string): Promise<string> {
    if (/@(c\.us|s\.whatsapp\.net)$/.test(jid)) return bareId(jid);
    if (!jid.endsWith('@lid')) return '';
    const known = phones.get(jid);
    if (known) return known;
    const found = await call<{ pn?: string }>(`/api/${session}/lids/${encodeURIComponent(jid)}`).catch(() => null);
    // The lid lookup fails on some WEBJS versions; the contact lookup still gives the number as an id.
    const pn = found?.pn ?? (await call<{ id?: string }>(`/api/contacts?contactId=${encodeURIComponent(jid)}&session=${session}`).catch(() => null))?.id;
    if (!pn || pn.endsWith('@lid')) return '';
    phones.set(jid, bareId(pn));
    return bareId(pn);
  }

  /**
   * The chat id WhatsApp uses for a phone number (often a lid), remembered for toPhone. WAHA's own lid lookup
   * fails on some versions of the WEBJS engine, so numbers the bot expects are learned this way.
   */
  async function learn(phone: string): Promise<string> {
    const found = await call<{ chatId?: string }>(`/api/contacts/check-exists?phone=${phone}&session=${session}`);
    const chat = found.chatId ?? `${phone}@c.us`;
    if (chat.endsWith('@lid')) phones.set(chat, phone);
    return chat;
  }

  return {
    toPhone,
    learn,
    /** The ids a mention of the bot may use: its phone number and, when known, its lid. */
    async botIds(): Promise<string[]> {
      const info = await call<{ status: string; me?: { id?: string; lid?: string } }>(`/api/sessions/${session}`);
      if (info.status !== 'WORKING' || !info.me?.id) throw new Error(`WhatsApp session ${config.session} is ${info.status}`);
      const phone = bareId(info.me.id);
      const lid = info.me.lid ?? (await learn(phone).catch(() => ''));
      return lid.endsWith('@lid') ? [phone, bareId(lid)] : [phone];
    },
    // The overview, because WAHA's chat messages endpoint fails on some versions of the WEBJS engine.
    lastMessages: () => call<ChatOverview[]>(`/api/${session}/chats/overview?limit=30`),
    async groups(): Promise<Array<{ id: string; name: string }>> {
      const raw = await call<Record<string, any>>(`/api/${session}/groups`);
      return Object.values(raw).map((g) => ({
        id: g.id?._serialized ?? g.id ?? '',
        name: g.subject ?? g.name ?? g.groupMetadata?.subject ?? '',
      }));
    },
    /**
     * Sends text, quoting a message when its id is given. A refused quote is retried without it.
     * A mention needs both "@<number>" in the text and that number's chat id in mentions.
     */
    async send(chat: string, text: string, replyTo?: string, mentions?: string[]): Promise<void> {
      const message = { session: config.session, chatId: chat, text, ...(mentions?.length ? { mentions } : {}) };
      if (replyTo) {
        try {
          await call('/api/sendText', { ...message, reply_to: replyTo });
          return;
        } catch (error) {
          console.error('[waha] quoted reply failed', (error as Error).message);
        }
      }
      await call('/api/sendText', message);
    },
    /**
     * The picture of a message, or null when it is not a usable one (wrong type, over the size limit, not downloadable).
     * `messageId` is the full id WAHA gives for the message itself; the short id of a quoted message is refused by WAHA.
     */
    async image(chat: string, messageId: string): Promise<DownloadedImage | null> {
      const info = await call<{ media?: { url?: string; mimetype?: string } }>(
        `/api/${session}/chats/${encodeURIComponent(chat)}/messages/${encodeURIComponent(messageId)}?downloadMedia=true`,
      );
      const { url, mimetype } = info.media ?? {};
      if (!url || !mimetype || !IMAGE_TYPES.test(mimetype)) return null;
      // WAHA writes its own internal address (127.0.0.1:3000) into the url, so only the path is used, on the configured address.
      const file = new URL(url, config.url);
      const response = await fetchFn(config.url + file.pathname + file.search, {
        headers: { 'X-Api-Key': config.apiKey },
        signal: AbortSignal.timeout(30_000),
      });
      if (!response.ok) return null;
      const data = Buffer.from(await response.arrayBuffer());
      return data.length <= MAX_IMAGE_BYTES ? { mimetype, data } : null;
    },
    /** The "typing..." indicator. Only decoration, so a failure is ignored. */
    async typing(chat: string, on: boolean): Promise<void> {
      await call(`/api/${on ? 'start' : 'stop'}Typing`, { session: config.session, chatId: chat }).catch(() => {});
    },
  };
}

/**
 * Returns one polling pass over the allowed chats (chat id => where to answer). The newest message of each chat,
 * when it is new and from someone else, goes to onMessage. Messages from before the bot started are ignored.
 *
 * ponytail: polling the last message only, so of two messages in the same chat within one interval the first is
 * missed; switch to WAHA webhooks once this runs on a server with a public address.
 */
export function chatPoller(
  client: Pick<ReturnType<typeof wahaClient>, 'lastMessages' | 'toPhone'> & Partial<Pick<ReturnType<typeof wahaClient>, 'image'>>,
  allowed: Map<string, string>,
  onMessage: (message: IncomingMessage) => void,
  startedAt = Date.now(),
) {
  const since = Math.floor(startedAt / 1000);
  const seen = new Set<string>();

  return async (): Promise<void> => {
    for (const chat of await client.lastMessages()) {
      const id = typeof chat.id === 'string' ? chat.id : chat.id._serialized ?? '';
      const answerTo = allowed.get(id);
      const raw = chat.lastMessage;
      // A picture without a caption has an empty body, but is still a message.
      if (!answerTo || !raw || raw.fromMe || !raw.id || (!raw.body && !isImage(raw)) || raw.timestamp < since || seen.has(raw.id)) continue;
      const message = await readWahaMessage(raw, answerTo, client.toPhone);
      const download = client.image;
      if (download && isImage(raw)) message.image = () => download(id, raw.id);
      seen.add(raw.id);
      // A Set keeps insertion order, so this drops the oldest id.
      if (seen.size > 1000) seen.delete(seen.values().next().value!);
      onMessage(message);
    }
  };
}
