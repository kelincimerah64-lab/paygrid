import assert from 'node:assert/strict';
import path from 'node:path';
import { test } from 'node:test';
import { parseMembers } from '../src/config.ts';
import { redact, resolveReadablePath } from '../src/guard.ts';
import { bareId, mentionsBot, stripMentions, type IncomingMessage } from '../src/whatsapp.ts';

const root = path.resolve('/var/www/paygrid');

test('code folders are readable', () => {
  assert.equal(resolveReadablePath(root, 'app/Services/BotTele/SupportFlow.php'), path.join(root, 'app/Services/BotTele/SupportFlow.php'));
  assert.ok(resolveReadablePath(root, 'config/bottele.php'));
  assert.ok(resolveReadablePath(root, 'docs/bot-tele.md'));
});

test('secrets, storage, vendor and paths outside the app are refused', () => {
  for (const requested of [
    '.env', '.env.backup', 'app/../.env', 'storage/logs/laravel.log', 'storage/oauth-private.key',
    'vendor/autoload.php', '../../etc/passwd', '/etc/passwd', 'config/../.env.bak-20261028',
    'database/database.sqlite', 'app/Services/BotTele/SupportFlow.php.bak-20261102', 'auth.json', '',
  ]) {
    assert.equal(resolveReadablePath(root, requested), null, requested);
  }
});

test('credentials are redacted', () => {
  const token = '8790072895:AAHF_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx';
  const out = redact([
    `POST https://api.telegram.org/bot${token}/sendMessage failed`,
    'BOTTELE_TELEGRAM_WEBHOOK_SECRET=abc123secretvalue',
    'X-Api-Key: waha-key-123456',
    '{"merchant_key":"hg-secret-key","name":"Toko"}',
    'key sk-ant-api03-abcdefghijklmnopqrstuv',
    'google AIzaSyA1234567890abcdefghijklmnopqrstu',
  ].join('\n'));

  for (const secret of [token, 'abc123secretvalue', 'waha-key-123456', 'hg-secret-key', 'sk-ant-api03-abcdefghijklmnopqrstuv', 'AIzaSyA1234567890abcdefghijklmnopqrstu']) {
    assert.ok(!out.includes(secret), `leaked ${secret}`);
  }
  assert.ok(out.includes('"name":"Toko"'));
});

test('members are parsed by phone number and invalid roles are dropped', () => {
  const members = parseMembers('+62 811-111:Farrel:pemilik, 62822:Koh:atasan,62833:X:admin');
  assert.deepEqual(members.get('62811111'), { name: 'Farrel', role: 'pemilik' });
  assert.deepEqual(members.get('62822'), { name: 'Koh', role: 'atasan' });
  assert.equal(members.has('62833'), false);
});

test('a bot answers its own mention or name, not the other bot', () => {
  const co = /\bco[\s-]*paygrid\b/i;
  const base: IncomingMessage = { id: '1', chat: 'g', sender: '1', fromMe: false, text: '', mentions: [] };
  assert.equal(mentionsBot({ ...base, mentions: ['77'] }, ['62811', '77'], co), true);
  assert.equal(mentionsBot({ ...base, mentions: ['88'] }, ['62811', '77'], co), false);
  assert.equal(mentionsBot({ ...base, text: 'Co PayGrid, status bot?' }, [], co), true);
  assert.equal(mentionsBot({ ...base, text: 'tanya data paygrid dong' }, [], co), false);
  assert.equal(stripMentions('@77 cek bot dong', ['62811', '77']), 'cek bot dong');
  assert.equal(bareId('62811:3@s.whatsapp.net'), '62811');
});
