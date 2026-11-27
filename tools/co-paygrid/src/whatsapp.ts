export interface IncomingMessage {
  id: string;
  chat: string;
  /** Phone number without "+", or '' when WhatsApp only gave a lid. An unknown number is never a member. */
  sender: string;
  fromMe: boolean;
  text: string;
  mentions: string[];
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
  mentionedIds?: Jid[];
  _data?: { author?: Jid; mentionedJidList?: Jid[] };
}

/** "62811:3@s.whatsapp.net" -> "62811"; the part after ":" is the device. */
export const bareId = (jid: string): string => jid.split('@')[0].split(':')[0];

const jidText = (jid: Jid | null | undefined): string => (typeof jid === 'string' ? jid : jid?._serialized ?? '');

/** WhatsApp may address people by lid, so senders and mentions are resolved to phone numbers where possible. */
export async function readWahaMessage(raw: WahaMessage, chat: string, toPhone: (jid: string) => Promise<string>): Promise<IncomingMessage> {
  const author = jidText(raw.participant) || jidText(raw._data?.author) || jidText(raw.from);
  const mentions: string[] = [];
  for (const jid of (raw.mentionedIds ?? raw._data?.mentionedJidList ?? []).map(jidText).filter(Boolean)) {
    mentions.push(...new Set([bareId(jid), await toPhone(jid)].filter(Boolean)));
  }

  return {
    id: raw.id,
    chat,
    sender: await toPhone(author),
    fromMe: Boolean(raw.fromMe),
    text: raw.body ?? '',
    mentions,
  };
}

/** True when the bot is tagged, by WhatsApp mention (phone or lid) or by writing its name. */
export function mentionsBot(message: IncomingMessage, botIds: string[], name: RegExp): boolean {
  return message.mentions.some((id) => botIds.includes(id)) || name.test(message.text);
}

/** The question without the "@<id>" mention tokens. */
export function stripMentions(text: string, botIds: string[]): string {
  return botIds.reduce((out, id) => out.replaceAll(`@${id}`, ''), text).trim();
}
