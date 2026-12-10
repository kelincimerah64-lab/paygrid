import { createHmac, timingSafeEqual } from 'node:crypto';
import { createServer, type Server } from 'node:http';
import type { WahaMessage } from './whatsapp.ts';

const MAX_BODY = 2 * 1024 * 1024;

/** WAHA signs the body with HMAC-SHA512 and the key set on the webhook, in the X-Webhook-Hmac header. */
export function validSignature(body: string, key: string, signature: string): boolean {
  const expected = Buffer.from(createHmac('sha512', key).update(body).digest('hex'));
  const given = Buffer.from(signature);
  return given.length === expected.length && timingSafeEqual(given, expected);
}

/**
 * Receives WAHA "message" events, forwarded by the PayGrid website (WAHA cannot reach this machine itself), and hands each
 * message of this session to `deliver`. Listens on this machine only. Answers 200 at once; the work goes on after it.
 */
export function webhookServer(options: {
  port: number;
  key: string;
  session: string;
  deliver: (chat: string, raw: WahaMessage) => Promise<void>;
}): Server {
  const server = createServer((request, response) => {
    const chunks: Buffer[] = [];
    let size = 0;
    request.on('data', (chunk: Buffer) => {
      size += chunk.length;
      if (size <= MAX_BODY) chunks.push(chunk);
    });
    request.on('end', () => {
      const body = Buffer.concat(chunks).toString('utf8');
      if (request.method !== 'POST' || size > MAX_BODY || !validSignature(body, options.key, String(request.headers['x-webhook-hmac'] ?? ''))) {
        response.writeHead(401).end();
        return;
      }
      response.writeHead(200).end('ok');
      try {
        const event = JSON.parse(body) as { event?: string; session?: string; payload?: WahaMessage };
        const raw = event.payload;
        if (event.event !== 'message' || event.session !== options.session || !raw?.from) return;
        options.deliver(raw.from, raw).catch((error) => console.error('[webhook]', (error as Error).message));
      } catch (error) {
        console.error('[webhook] unreadable event', (error as Error).message);
      }
    });
  });
  server.listen(options.port, '127.0.0.1');
  return server;
}
