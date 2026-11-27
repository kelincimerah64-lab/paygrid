import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadConfig, toChatId } from '../src/config.js';

const filled = {
  DISCORD_TOKEN: 'd-token',
  ALERT_CHANNEL_ID: '123',
  WAHA_URL: 'http://waha.example:3000/',
  WAHA_API_KEY: 'key',
  WA_GROUP_ID: '1203630@g.us',
};

test('missing variables are named, never their values', () => {
  assert.throws(
    () => loadConfig({ ...filled, DISCORD_TOKEN: '  ', WAHA_API_KEY: '' }),
    (error) => {
      assert.match(error.message, /DISCORD_TOKEN, WAHA_API_KEY/);
      assert.ok(!error.message.includes('d-token'));
      return true;
    },
  );
});

test('ALERT_CHANNEL_ID and ALERT_KEYWORDS take several values separated by commas', () => {
  const config = loadConfig({ ...filled, ALERT_CHANNEL_ID: ' 111, 222 ,,333 ', ALERT_KEYWORDS: ' Alert, ,LOGIN ' });

  assert.deepEqual(config.channelIds, ['111', '222', '333']);
  assert.deepEqual(config.keywords, ['alert', 'login']);
  assert.deepEqual(loadConfig(filled).keywords, []);
});

test('WA_GROUP_ID takes phone numbers and group ids', () => {
  assert.equal(toChatId('0812-3456-789'), '628123456789@c.us');
  assert.equal(toChatId('+1 (555) 010‑1234'), '15550101234@c.us');
  assert.equal(toChatId('1203630@g.us'), '1203630@g.us');
  assert.deepEqual(loadConfig({ ...filled, WA_GROUP_ID: '08123456789, 1203630@g.us,' }).waTargets, ['628123456789@c.us', '1203630@g.us']);
});

test('defaults: session "default", 3 retries, and no trailing slash on the WAHA address', () => {
  const config = loadConfig(filled);

  assert.equal(config.wahaUrl, 'http://waha.example:3000');
  assert.equal(config.wahaSession, 'default');
  assert.equal(config.retries, 3);
  assert.equal(config.retryDelayMs, 3000);
});

test('only the listed variables are required, so the test scripts need no Discord settings', () => {
  const config = loadConfig({ WAHA_URL: 'http://w', WAHA_API_KEY: 'k', WAHA_SESSION: 'assistant', SEND_RETRIES: '1' }, ['WAHA_URL', 'WAHA_API_KEY']);

  assert.equal(config.wahaSession, 'assistant');
  assert.equal(config.retries, 1);
});
