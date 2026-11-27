import { fileURLToPath } from 'node:url';
import { Client, Events, GatewayIntentBits } from 'discord.js';
import { loadConfig } from './config.js';
import { createForwarder } from './forwarder.js';
import { restartRequested } from './restart.js';
import { createStatus } from './status.js';
import { sendWhatsApp } from './waha.js';

let config;
try {
  config = loadConfig();
} catch (error) {
  console.error(error.message);
  process.exit(1);
}

// MessageContent is a privileged intent: switch it on in the Discord Developer Portal (Bot > Privileged Gateway Intents),
// otherwise the text and embeds of messages cannot be read.
const client = new Client({
  intents: [GatewayIntentBits.Guilds, GatewayIntentBits.GuildMessages, GatewayIntentBits.MessageContent],
});

// Read by other tools (Co PayGrid) to report on this bot.
const status = createStatus(fileURLToPath(new URL('../status.json', import.meta.url)));

const forwarder = createForwarder({
  config,
  send: (text) => sendWhatsApp(text, config),
  selfId: () => client.user?.id,
  onResult: (result) => status.record(result),
});

client.once(Events.ClientReady, (ready) => {
  const names = config.channelIds.map((id) => {
    const channel = ready.channels.cache.get(id);
    return channel ? `#${channel.name}` : `${id} (tidak ditemukan atau tanpa akses)`;
  });
  console.log(`Login sebagai ${ready.user.tag}. Memantau ${names.length} channel: ${names.join(', ')}.`);
  status.heartbeat(true, names);
  setInterval(() => status.heartbeat(client.isReady()), 60_000);
});
client.on(Events.MessageCreate, (message) => forwarder.handle(message));
client.on(Events.Error, (error) => console.error(`Error Discord: ${error.message}`));
client.on(Events.Warn, (info) => console.warn(`Peringatan Discord: ${info}`));

// A restart approved in Co PayGrid: exit, and pm2 or scripts/keep-running.js starts a fresh process.
const restartFile = process.env.ALERT_RESTART_FILE?.trim() || fileURLToPath(new URL('../restart-request.json', import.meta.url));
const startedAt = new Date();
setInterval(async () => {
  if (!restartRequested(restartFile, startedAt)) return;
  console.log('Restart diminta lewat Co PayGrid, bot berhenti untuk dinyalakan ulang.');
  await client.destroy();
  process.exit(0);
}, 5_000);

// A stray rejected promise must not take the bot down. Any other uncaught error still exits, so pm2 restarts a clean process.
process.on('unhandledRejection', (reason) => console.error('Promise ditolak tanpa penanganan:', reason));

for (const signal of ['SIGINT', 'SIGTERM']) {
  process.on(signal, async () => {
    console.log(`${signal} diterima, bot berhenti.`);
    await client.destroy();
    process.exit(0);
  });
}

try {
  await client.login(config.discordToken);
} catch (error) {
  console.error(`Login Discord gagal: ${error.message}`);
  process.exit(1);
}
