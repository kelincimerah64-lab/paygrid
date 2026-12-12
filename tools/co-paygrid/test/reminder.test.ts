import assert from 'node:assert/strict';
import { test } from 'node:test';
import { parseTimes, reminders } from '../src/reminder.ts';

// WIB is UTC+7: 07:55Z is 14:55 in Jakarta.
const at = (iso: string) => () => new Date(iso);

test('only real times of day are kept', () => {
  assert.deepEqual(parseTimes('07:55, 14:55 ,x,25:99,9:5'), ['07:55', '14:55']);
  assert.deepEqual(parseTimes(undefined), []);
});

test('the reminder goes to every group once, in the minute of a set time', async () => {
  const sent: string[] = [];
  const tick = reminders({ times: ['14:55'], text: 'isi saldo', groupIds: ['a@g.us', 'b@g.us'], send: async (chat, text) => void sent.push(`${chat}:${text}`) }, at('2026-12-12T07:55:20Z'));

  await tick();
  await tick();

  assert.deepEqual(sent, ['a@g.us:isi saldo', 'b@g.us:isi saldo']);
});

test('nothing is sent outside a set time', async () => {
  const sent: string[] = [];
  const tick = reminders({ times: ['14:55'], text: 'x', groupIds: ['a@g.us'], send: async (chat) => void sent.push(chat) }, at('2026-12-12T07:56:00Z'));

  await tick();

  assert.deepEqual(sent, []);
});

test('a failed send does not stop the other groups and is not retried', async () => {
  const sent: string[] = [];
  const send = async (chat: string) => {
    if (chat === 'a@g.us') throw new Error('WAHA down');
    sent.push(chat);
  };
  const tick = reminders({ times: ['22:55'], text: 'x', groupIds: ['a@g.us', 'b@g.us'], send }, at('2026-12-12T15:55:00Z'));

  await tick();
  await tick();

  assert.deepEqual(sent, ['b@g.us']);
});
