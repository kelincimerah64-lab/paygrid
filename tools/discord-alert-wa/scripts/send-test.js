// Sends one made-up alert to the WhatsApp group through WAHA, without waiting for a real alert and without Discord.
// Needs WAHA_URL, WAHA_API_KEY and WA_GROUP_ID (and WAHA_SESSION, default "default"). Run: npm run test:send
import { loadConfig } from '../src/config.js';
import { buildWaMessage, messageToAlertText } from '../src/format.js';
import { sendWhatsApp } from '../src/waha.js';

let config;
try {
  config = loadConfig(process.env, ['WAHA_URL', 'WAHA_API_KEY', 'WA_GROUP_ID']);
} catch (error) {
  console.error(error.message);
  process.exit(1);
}

// Same shape as a real alert: an embed with a description and fields. All data is made up.
const sampleAlert = {
  cleanContent: '',
  attachments: { size: 0 },
  embeds: [
    {
      title: '🔒 [TES] User Password Reset',
      description: '**Performed By**\n• User: Admin (admin@example.com)\n• Role: SUPERADMIN',
      fields: [
        { name: 'User', value: 'Budi (budi@example.com)' },
        { name: 'IP Address', value: '`203.0.113.10`' },
        { name: 'Time', value: '2026-11-20 01:44:03 WIB' },
      ],
    },
  ],
};

const text = buildWaMessage(messageToAlertText(sampleAlert), new Date());
console.log(`--- pesan yang dikirim ---\n${text}\n--------------------------`);

try {
  const result = await sendWhatsApp(text, config);
  console.log('Terkirim. Jawaban WAHA:', JSON.stringify(result).slice(0, 300));
} catch (error) {
  console.error(`GAGAL: ${error.message}`);
  process.exit(1);
}
