import assert from 'node:assert/strict';
import path from 'node:path';
import { test } from 'node:test';
import { parseMembers } from '../src/config.ts';
import { redact, resolveReadablePath } from '../src/guard.ts';
import { addressedToBot, bareId, stripMentions, type IncomingMessage } from '../src/whatsapp.ts';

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

test('in a group the bot answers only when tagged or replied to; a private chat needs neither', () => {
  const base: IncomingMessage = { id: '1', chat: '120@g.us', sender: '1', fromMe: false, text: '', mentions: [], quotedAuthor: [] };
  assert.equal(addressedToBot({ ...base, chat: '62811@c.us', text: 'halo' }, ['77']), true);
  const ids = ['62811', '77'];
  assert.equal(addressedToBot({ ...base, mentions: ['77'] }, ids), true);
  assert.equal(addressedToBot({ ...base, quotedAuthor: ['62811'] }, ids), true);
  assert.equal(addressedToBot({ ...base, mentions: ['88'], quotedAuthor: ['99'] }, ids), false);
  assert.equal(addressedToBot({ ...base, text: 'Co PayGrid, status bot?' }, ids), false);
  assert.equal(stripMentions('@77 cek bot dong', ['62811', '77']), 'cek bot dong');
  assert.equal(bareId('62811:3@s.whatsapp.net'), '62811');
});
