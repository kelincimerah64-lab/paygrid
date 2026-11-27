import assert from 'node:assert/strict';
import { test } from 'node:test';
import { maskPersonal } from '../src/guard.ts';

test('emails, phone numbers and long numbers are hidden from log lines', () => {
  const out = maskPersonal('user budi.s@toko.co.id hp 081234567890 / +6281234567890 rek 1234567890 nik 3171012345678901');

  assert.equal(out, 'user [email] hp [phone] / [phone] rek [number] nik [number]');
});

test('times, ids, line numbers and IP addresses stay readable', () => {
  const line = '[2026-11-27 04:31:50] production.ERROR: id 9f10adff-a4fa-466e-ab28-d72c18265d6b at SupportFlow.php:123456 from 34.101.88.89 HGT-261127-4821';

  assert.equal(maskPersonal(line), line);
});
