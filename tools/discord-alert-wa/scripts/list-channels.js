// Lists every server the bot is in and its text channels with their IDs, to find ALERT_CHANNEL_ID without joining the server.
// Needs only DISCORD_TOKEN, and the bot must already be invited to the server. Read only: sends nothing. Run: npm run channels
import { ChannelType, Client, Events, GatewayIntentBits } from 'discord.js';
import { loadConfig } from '../src/config.js';

let config;
try {
  config = loadConfig(process.env, ['DISCORD_TOKEN']);
} catch (error) {
  console.error(error.message);
  process.exit(1);
}

const client = new Client({ intents: [GatewayIntentBits.Guilds] });

client.once(Events.ClientReady, async (ready) => {
  console.log(`Login sebagai ${ready.user.tag}.`);

  try {
    if (client.guilds.cache.size === 0) {
      console.log('Bot belum ada di server mana pun. Admin server harus membuka link undangan bot dulu.');
    }

    for (const guild of client.guilds.cache.values()) {
      console.log(`\nServer: ${guild.name} (${guild.id})`);

      const channels = await guild.channels.fetch();
      const textChannels = [...channels.values()]
        .filter((channel) => channel && (channel.type === ChannelType.GuildText || channel.type === ChannelType.GuildAnnouncement))
        .sort((a, b) => a.rawPosition - b.rawPosition);

      for (const channel of textChannels) {
        const access = channel.viewable ? 'bot bisa membaca' : 'bot TIDAK punya akses';
        console.log(`  #${channel.name}  |  ${channel.id}  |  ${access}`);
      }
    }
  } catch (error) {
    console.error(`GAGAL membaca daftar channel: ${error.message}`);
    process.exitCode = 1;
  } finally {
    await client.destroy();
  }
});

try {
  await client.login(config.discordToken);
} catch (error) {
  console.error(`Login Discord gagal: ${error.message}`);
  process.exit(1);
}
