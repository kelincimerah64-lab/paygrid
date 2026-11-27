import assert from 'node:assert/strict';
import { test } from 'node:test';
import { buildWaMessage, embedToText, formatWib, messageToAlertText, toWhatsAppText } from '../src/format.js';

test('formatWib shows the time in WIB, also across midnight', () => {
  assert.equal(formatWib(new Date('2026-11-20T01:44:03+07:00')), '20/11/2026 01:44:03 WIB');
  assert.equal(formatWib(new Date('2026-11-19T17:05:09Z')), '20/11/2026 00:05:09 WIB');
});

test('toWhatsAppText turns Discord markdown into WhatsApp text', () => {
  assert.equal(toWhatsAppText('**Role**: `SUPERADMIN`'), '*Role*: SUPERADMIN');
  assert.equal(toWhatsAppText('[buka](https://example.com/a)'), 'buka (https://example.com/a)');
  assert.equal(toWhatsAppText('a\n\n\n\nb'), 'a\n\nb');
  assert.equal(toWhatsAppText(undefined), '');
});

test('an embed is read completely: title, description and fields', () => {
  const text = embedToText({
    title: '[ALERT] Reset',
    description: '**Performed By**\n• User: Admin',
    fields: [
      { name: 'IP Address', value: '`203.0.113.10`' },
      { name: 'Detail', value: 'baris 1\nbaris 2' },
    ],
  });

  assert.equal(text, '*[ALERT] Reset*\n*Performed By*\n• User: Admin\n\n*IP Address*: 203.0.113.10\n*Detail*\nbaris 1\nbaris 2');
});

test('plain text and embeds of one message are both forwarded', () => {
  const text = messageToAlertText({
    cleanContent: 'Server down',
    embeds: [{ description: 'Detail di embed' }],
    attachments: { size: 2 },
  });

  assert.equal(text, 'Server down\n\nDetail di embed\n\n📎 2 lampiran (lihat di Discord)');
});

test('a message with nothing readable gives an empty text', () => {
  assert.equal(messageToAlertText({ cleanContent: '', embeds: [], attachments: { size: 0 } }), '');
});

test('the WhatsApp message has the header, the alert and the WIB time', () => {
  const text = buildWaMessage('isi alert', new Date('2026-11-20T01:44:03+07:00'));

  assert.equal(text, '🚨 ALERT\n\nisi alert\n\n🕒 20/11/2026 01:44:03 WIB');
});

test('the header names the Discord channel when it is known', () => {
  const text = buildWaMessage('isi', new Date('2026-11-20T01:44:03+07:00'), 'ina-login');

  assert.ok(text.startsWith('🚨 ALERT · #ina-login\n\nisi'));
});

test('a very long alert is cut so WhatsApp accepts it', () => {
  const text = buildWaMessage('x'.repeat(5000), new Date('2026-11-20T01:44:03+07:00'));

  assert.ok(text.length < 3700);
  assert.ok(text.includes('…'));
  assert.ok(text.endsWith('WIB'));
});
