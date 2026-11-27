import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createForwarder } from '../src/forwarder.js';

const config = { channelIds: ['111', '333'], keywords: [] };

const makeLogger = () => {
  const lines = [];
  return { lines, log: (m) => lines.push(`log: ${m}`), warn: (m) => lines.push(`warn: ${m}`), error: (m) => lines.push(`error: ${m}`) };
};

const alert = (overrides = {}) => ({
  id: 'm1',
  channelId: '111',
  channel: { name: 'kitatrust-login' },
  author: { id: 'webhook-9', bot: true },
  cleanContent: '',
  embeds: [{ description: 'Password reset untuk Budi' }],
  attachments: { size: 0 },
  createdAt: new Date('2026-11-20T01:44:03+07:00'),
  ...overrides,
});

test('an alert from a bot or webhook in the alert channel is forwarded', async () => {
  const sent = [];
  const forwarder = createForwarder({ config, send: async (t) => sent.push(t), logger: makeLogger() });

  await forwarder.handle(alert());

  assert.equal(sent.length, 1);
  assert.equal(sent[0], '🚨 ALERT · #kitatrust-login\n\nPassword reset untuk Budi\n\n🕒 20/11/2026 01:44:03 WIB');
});

test('every listed channel is forwarded, with its own name in the header', async () => {
  const sent = [];
  const forwarder = createForwarder({ config, send: async (t) => sent.push(t), logger: makeLogger() });

  await forwarder.handle(alert({ id: 'x', channelId: '333', channel: { name: 'hilogate-login' } }));

  assert.equal(sent.length, 1);
  assert.ok(sent[0].startsWith('🚨 ALERT · #hilogate-login'));
});

test('with keywords set, only messages containing one of them are forwarded (any case)', async () => {
  const sent = [];
  const logger = makeLogger();
  const forwarder = createForwarder({ config: { ...config, keywords: ['alert'] }, send: async (t) => sent.push(t), logger });

  await forwarder.handle(alert({ id: 'a', embeds: [{ title: '[ALERT] API Key Used From Non-Whitelisted IP' }] }));
  await forwarder.handle(alert({ id: 'b', embeds: [{ description: 'Server sehat, tidak ada masalah' }] }));

  assert.equal(sent.length, 1);
  assert.ok(sent[0].includes('[ALERT] API Key Used'));
  assert.ok(logger.lines.some((line) => line.includes('Pesan b tidak mengandung kata kunci')));
});

test('with known IPs set, every alert is still sent and labelled by its client IP', async () => {
  const sent = [];
  const forwarder = createForwarder({ config: { ...config, knownIps: ['203.0.113.10', '2001:db8::a'] }, send: async (t) => sent.push(t), logger: makeLogger() });
  const withIp = (...ips) => alert({ embeds: [{ description: ips.map((ip) => `• **IP Address:** \`${ip}\``).join('\n') }] });

  await forwarder.handle(withIp('203.0.113.10'));
  await forwarder.handle(withIp('2001:DB8::A'));
  await forwarder.handle(withIp('203.0.113.100'));
  await forwarder.handle(withIp('203.0.113.10', '198.51.100.7'));
  await forwarder.handle(alert());

  assert.equal(sent.length, 5);
  assert.ok(sent[0].startsWith('🚨 ALERT · #kitatrust-login\n✅ IP dikenal\n\n'));
  assert.ok(sent[1].includes('✅ IP dikenal'));
  assert.ok(sent[2].includes('⚠️ IP TIDAK DIKENAL'));
  assert.ok(sent[3].includes('⚠️ IP TIDAK DIKENAL'));
  assert.ok(!/IP dikenal|IP TIDAK DIKENAL/.test(sent[4]));
});

test('messages in other channels are ignored', async () => {
  const sent = [];
  const forwarder = createForwarder({ config, send: async (t) => sent.push(t), logger: makeLogger() });

  await forwarder.handle(alert({ channelId: '222' }));

  assert.equal(sent.length, 0);
});

test('the bot does not forward its own messages', async () => {
  const sent = [];
  const forwarder = createForwarder({ config, send: async (t) => sent.push(t), selfId: () => 'webhook-9', logger: makeLogger() });

  await forwarder.handle(alert());

  assert.equal(sent.length, 0);
});

test('a message without text or embed is skipped', async () => {
  const sent = [];
  const logger = makeLogger();
  const forwarder = createForwarder({ config, send: async (t) => sent.push(t), logger });

  await forwarder.handle(alert({ embeds: [] }));

  assert.equal(sent.length, 0);
  assert.match(logger.lines[0], /dilewati/);
});

test('a failed send is logged and does not stop the next alert', async () => {
  const sent = [];
  const logger = makeLogger();
  let call = 0;
  const forwarder = createForwarder({
    config,
    send: async (t) => {
      call += 1;
      if (call === 1) throw new Error('WAHA menolak');
      sent.push(t);
    },
    logger,
  });

  await forwarder.handle(alert({ id: 'a' }));
  await forwarder.handle(alert({ id: 'b' }));

  assert.equal(sent.length, 1);
  assert.ok(logger.lines.some((line) => line.startsWith('error:') && line.includes('Alert a GAGAL')));
  assert.ok(logger.lines.some((line) => line.includes('Alert b terkirim')));
});

test('alerts that arrive together are sent in order, one at a time', async () => {
  const order = [];
  const forwarder = createForwarder({
    config,
    send: async (text) => {
      order.push(`mulai ${text.includes('satu') ? 1 : 2}`);
      await new Promise((resolve) => setTimeout(resolve, text.includes('satu') ? 30 : 1));
      order.push(`selesai ${text.includes('satu') ? 1 : 2}`);
    },
    logger: makeLogger(),
  });

  await Promise.all([
    forwarder.handle(alert({ id: '1', embeds: [{ description: 'satu' }] })),
    forwarder.handle(alert({ id: '2', embeds: [{ description: 'dua' }] })),
  ]);

  assert.deepEqual(order, ['mulai 1', 'selesai 1', 'mulai 2', 'selesai 2']);
});
