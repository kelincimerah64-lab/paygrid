import { randomInt } from 'node:crypto';
import { promises as fs } from 'node:fs';
import type { Member } from './config.ts';
import type { IncomingMessage } from './whatsapp.ts';

export type FeatureStatus = 'baru' | 'diterima' | 'ditolak' | 'selesai';

export interface FeatureRequest {
  code: string;
  status: FeatureStatus;
  text: string;
  requester: { number: string; name: string };
  /** Where it was asked, and where the decision is reported. */
  chat: string;
  createdAt: string;
  decidedAt?: string;
  note?: string;
}

// No 0/O/1/I so codes are easy to read and type on a phone.
const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

export class FeatureStore {
  constructor(private readonly file: string) {}

  async all(): Promise<FeatureRequest[]> {
    try {
      return JSON.parse(await fs.readFile(this.file, 'utf8'));
    } catch (error) {
      // Only a missing file means "none yet". A broken one must not be overwritten with an empty list.
      if ((error as NodeJS.ErrnoException).code === 'ENOENT') return [];
      throw error;
    }
  }

  async add(input: Pick<FeatureRequest, 'text' | 'requester' | 'chat'>): Promise<FeatureRequest> {
    const requests = await this.all();
    let code = '';
    do {
      code = `REQ-${Array.from({ length: 4 }, () => ALPHABET[randomInt(ALPHABET.length)]).join('')}`;
    } while (requests.some((r) => r.code === code));
    const request: FeatureRequest = { ...input, code, status: 'baru', createdAt: new Date().toISOString() };
    await this.save([...requests, request]);
    return request;
  }

  async update(code: string, changes: Partial<FeatureRequest>): Promise<void> {
    const requests = await this.all();
    Object.assign(requests.find((r) => r.code === code) ?? {}, changes);
    await this.save(requests);
  }

  private async save(requests: FeatureRequest[]): Promise<void> {
    await fs.writeFile(this.file, JSON.stringify(requests, null, 2));
  }
}

const NEW = /^(?:request|permintaan|req)\s+fitur(?:\s+baru)?\b\s*[:,-]?\s*(.*)$/is;
const LIST = /^(?:daftar|list)\s+(?:request|permintaan)(?:\s+fitur)?[.?!]?$/i;
const DECIDE = /^(terima|tolak|selesai)\s+(REQ-[A-Z0-9]{4})\b\s*(.*)$/is;
const NEXT: Record<string, FeatureStatus> = { terima: 'diterima', tolak: 'ditolak', selesai: 'selesai' };
/** Which statuses each decision may start from. */
const ALLOWED: Record<string, FeatureStatus[]> = { terima: ['baru'], tolak: ['baru', 'diterima'], selesai: ['baru', 'diterima'] };

export interface FeatureDeps {
  store: FeatureStore;
  /** Phone numbers with the role "pemilik". */
  owners: string[];
  send: (chat: string, text: string) => Promise<void>;
  /** A short read-only plan for the request, written by the AI. */
  draft: (text: string, member: Member) => Promise<string>;
}

/**
 * Feature requests typed as commands: recorded without the AI, decided only by an owner in private.
 * Returns false for every other message. Nothing here changes any code.
 */
export function createFeatureRequests({ store, owners, send, draft }: FeatureDeps) {
  return async function handle(message: IncomingMessage, member: Member, raw: string): Promise<boolean> {
    const text = raw.trim();

    if (LIST.test(text)) {
      const requests = (await store.all()).slice(-15);
      await send(message.chat, requests.length
        ? `*Permintaan fitur*\n${requests.map((r) => `• ${r.code} | ${r.status} | ${r.requester.name} | ${r.text.slice(0, 120)}`).join('\n')}`
        : 'Belum ada permintaan fitur.');
      return true;
    }

    const created = text.match(NEW);
    if (created) {
      const wanted = created[1].trim();
      if (wanted.length < 10) {
        await send(message.chat, 'Tulis penjelasannya sekalian, contoh:\nrequest fitur: filter withdrawal gagal per bank');
        return true;
      }
      const request = await store.add({ text: wanted.slice(0, 1500), requester: { number: message.sender, name: member.name }, chat: message.chat });
      await send(message.chat, `📝 Dicatat sebagai ${request.code}. Menunggu keputusan pemilik.`);

      const plan = await draft(request.text, member).catch(() => 'Draf tidak bisa dibuat sekarang.');
      for (const owner of owners) {
        await send(`${owner}@c.us`, [
          `📝 Permintaan fitur ${request.code} dari ${member.name}:`,
          request.text,
          '',
          plan,
          '',
          `Balas "terima ${request.code}", "tolak ${request.code} <alasan>", atau "selesai ${request.code}".`,
        ].join('\n'));
      }
      return true;
    }

    const decision = text.match(DECIDE);
    if (!decision) return false;
    if (member.role !== 'pemilik' || message.chat.endsWith('@g.us')) {
      await send(message.chat, 'Keputusan permintaan fitur hanya dari pemilik lewat chat pribadi.');
      return true;
    }
    const verb = decision[1].toLowerCase();
    const code = decision[2].toUpperCase();
    const note = decision[3].trim();
    const request = (await store.all()).find((r) => r.code === code);
    if (!request) {
      await send(message.chat, `${code} tidak ditemukan.`);
      return true;
    }
    if (!ALLOWED[verb].includes(request.status)) {
      await send(message.chat, `${code} sudah ${request.status}.`);
      return true;
    }

    await store.update(code, { status: NEXT[verb], decidedAt: new Date().toISOString(), note });
    const line = `${code} ${NEXT[verb]}: ${request.text.slice(0, 120)}${note ? `\nCatatan: ${note}` : ''}`;
    for (const chat of new Set([request.chat, message.chat])) await send(chat, line);
    return true;
  };
}
