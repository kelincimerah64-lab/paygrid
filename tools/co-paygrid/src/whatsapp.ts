export interface IncomingMessage {
  id: string;
  chat: string;
  /** Phone number without "+", or '' when WhatsApp only gave a lid. An unknown number is never a member. */
  sender: string;
  /** The name the sender has on WhatsApp. */
  senderName?: string;
  /** When it was sent, in seconds. */
  sentAt?: number;
  fromMe: boolean;
  text: string;
  mentions: string[];
  /** Ids of whoever wrote the message this one replies to, and its text. Empty when it is not a reply. */
  quotedAuthor: string[];
  quotedText?: string;
  /** Set when the message carries a picture. Downloads it (null when it cannot be had); only called for a message that is answered. */
  image?: () => Promise<DownloadedImage | null>;
}

export interface DownloadedImage {
  mimetype: string;
  data: Buffer;
}

type Jid = string | { _serialized?: string };

/** The parts of a WAHA (WEBJS engine) message the bot reads. */
export interface WahaMessage {
  id: string;
  timestamp: number;
  from?: string;
  participant?: string | null;
  fromMe?: boolean;
  body?: string;
  hasMedia?: boolean;
  mentionedIds?: Jid[];
  replyTo?: { participant?: Jid; body?: string } | null;
  _data?: { author?: Jid; mentionedJidList?: Jid[]; quotedParticipant?: Jid; quotedMsg?: { body?: string }; type?: string; mimetype?: string; notifyName?: string };
}

/** A picture (the body is then its caption, empty when it has none). */
export const isImage = (raw: WahaMessage): boolean =>
  Boolean(raw.hasMedia) && (raw._data?.type === 'image' || Boolean(raw._data?.mimetype?.startsWith('image/')));

/** "62811:3@s.whatsapp.net" -> "62811"; the part after ":" is the device. */
export const bareId = (jid: string): string => jid.split('@')[0].split(':')[0];

const jidText = (jid: Jid | null | undefined): string => (typeof jid === 'string' ? jid : jid?._serialized ?? '');

/** WhatsApp may address people by lid, so senders and mentions are resolved to phone numbers where possible. */
export async function readWahaMessage(raw: WahaMessage, chat: string, toPhone: (jid: string) => Promise<string>): Promise<IncomingMessage> {
  const author = jidText(raw.participant) || jidText(raw._data?.author) || jidText(raw.from);
  /** A jid's own id plus the phone number behind it, when they differ. */
  const idsOf = async (jid: string) => (jid ? [...new Set([bareId(jid), await toPhone(jid)].filter(Boolean))] : []);
  const mentions: string[] = [];
  for (const jid of (raw.mentionedIds ?? raw._data?.mentionedJidList ?? []).map(jidText)) {
    mentions.push(...(await idsOf(jid)));
  }

  return {
    quotedAuthor: await idsOf(jidText(raw.replyTo?.participant) || jidText(raw._data?.quotedParticipant)),
    quotedText: raw.replyTo?.body ?? raw._data?.quotedMsg?.body ?? '',
    id: raw.id,
    chat,
    sender: await toPhone(author),
    senderName: raw._data?.notifyName,
    sentAt: raw.timestamp,
    fromMe: Boolean(raw.fromMe),
    text: raw.body ?? '',
    mentions,
  };
}

/**
 * A private chat is always meant for the bot. In a group it takes a WhatsApp mention of the bot (phone or lid)
 * or a reply to one of its messages.
 */
export function addressedToBot(message: IncomingMessage, botIds: string[]): boolean {
  return !message.chat.endsWith('@g.us') || [...message.mentions, ...message.quotedAuthor].some((id) => botIds.includes(id));
}

/** The question without the "@<id>" mention tokens. */
export function stripMentions(text: string, botIds: string[]): string {
  return botIds.reduce((out, id) => out.replaceAll(`@${id}`, ''), text).trim();
}
