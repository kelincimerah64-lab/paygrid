import type { ActionResult } from './actions.ts';
import type { Member } from './config.ts';
import { parseDecision, type RequestStore } from './requests.ts';
import type { IncomingMessage } from './whatsapp.ts';

/** The one thing that can be run. It is typed as a command, so no AI decides what happens. */
const RESTART = /^(tolong\s+)?restart\s+(bot\s+)?alert(\s+(dong|ya|yaa|bro))?[.!]?$/i;

export interface ApprovalsDeps {
  store: RequestStore;
  /** Phone numbers with the role "pemilik". */
  owners: string[];
  send: (chat: string, text: string) => Promise<void>;
  run: (code: string) => Promise<ActionResult>;
}

/**
 * Handles the restart command and the owner's decision. Returns false for every other message, which is then
 * answered by the AI. Only an owner, writing in private, can approve; a request is decided once.
 */
export function createApprovals({ store, owners, send, run }: ApprovalsDeps) {
  const privateChat = (phone: string) => `${phone}@c.us`;

  return async function handle(message: IncomingMessage, member: Member, text: string): Promise<boolean> {
    if (RESTART.test(text.trim())) {
      const request = await store.create({
        requester: { number: message.sender, name: member.name },
        question: text,
        summary: 'Restart bot alert',
        plan: 'Minta bot alert berhenti, lalu dinyalakan ulang otomatis.',
        risk: 'Alert yang masuk Discord selama restart (sekitar 20 detik) tidak diteruskan ke WhatsApp.',
        // Where to report the result.
        sessionId: message.chat,
      });
      for (const owner of owners) {
        await send(privateChat(owner), [
          `🔔 Permintaan ${request.code} dari ${member.name}: ${request.summary}`,
          `⚠️ ${request.risk}`,
          `Balas "approve ${request.code}" untuk menjalankan, atau "tolak ${request.code} <alasan>". Berlaku 24 jam.`,
        ].join('\n'));
      }
      if (!owners.includes(message.sender) || message.chat !== privateChat(message.sender)) {
        await send(message.chat, `${member.name}, ⏳ menunggu persetujuan pemilik (kode ${request.code}).`);
      }
      return true;
    }

    const decision = parseDecision(text);
    if (!decision) return false;
    if (member.role !== 'pemilik' || message.chat.endsWith('@g.us')) {
      await send(message.chat, 'Persetujuan hanya bisa diberikan pemilik lewat chat pribadi.');
      return true;
    }
    const request = await store.findPending(decision.code);
    if (!request) {
      await send(message.chat, `Kode ${decision.code} tidak ditemukan, sudah diputuskan, atau sudah lewat 24 jam.`);
      return true;
    }

    const origin = request.sessionId ?? message.chat;
    const report = async (line: string) => {
      for (const chat of new Set([origin, message.chat])) await send(chat, line);
    };
    const decidedAt = new Date().toISOString();

    if (decision.kind === 'reject') {
      await store.update(request.code, { status: 'rejected', decidedAt, note: decision.note });
      await report(`Permintaan ${request.code} dibatalkan.${decision.note ? ` Alasan: ${decision.note}` : ''}`);
      return true;
    }

    // Marked before running, so a second "approve" finds nothing.
    await store.update(request.code, { status: 'approved', decidedAt, note: decision.note });
    await send(message.chat, `${request.code} disetujui, sedang dijalankan.`);
    const result = await run(request.code);
    await store.update(request.code, { status: result.ok ? 'done' : 'failed' });
    await report(`${result.ok ? '✅' : '❌'} ${request.code}: ${result.text}`);
    return true;
  };
}
