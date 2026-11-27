import { buildWaMessage, ipLabel, messageToAlertText } from './format.js';

/**
 * Decides which Discord messages become WhatsApp messages and sends them one at a time, in the order
 * they arrived. Messages from other bots and webhooks are kept on purpose: that is where the alerts come from.
 * Only the bot's own messages are skipped, so it can never answer itself.
 * handle() never rejects: a failure is logged and the next alert is still forwarded.
 */
export function createForwarder({ config, send, selfId = () => undefined, logger = console, now = () => new Date(), onResult = () => {} }) {
  let queue = Promise.resolve();

  async function forward(message) {
    const body = messageToAlertText(message);
    if (!body) {
      logger.log(`Pesan ${message.id} di channel alert tidak berisi teks atau embed, dilewati.`);
      return;
    }

    const summary = { title: body.split('\n')[0].replaceAll('*', '').slice(0, 100), channel: message.channel?.name };
    const keywords = config.keywords ?? [];
    if (keywords.length > 0 && !keywords.some((word) => body.toLowerCase().includes(word))) {
      logger.log(`Pesan ${message.id} tidak mengandung kata kunci, dilewati.`);
      onResult({ ...summary, result: 'skipped' });
      return;
    }

    try {
      await send(buildWaMessage(body, message.createdAt ?? now(), message.channel?.name, ipLabel(body, config.knownIps)));
      logger.log(`Alert ${message.id} terkirim ke WhatsApp.`);
      onResult({ ...summary, result: 'sent' });
    } catch (error) {
      logger.error(`Alert ${message.id} GAGAL dikirim setelah semua percobaan: ${error.message}`);
      onResult({ ...summary, result: 'failed', error: error.message });
    }
  }

  return {
    handle(message) {
      if (!config.channelIds.includes(message.channelId)) {
        return Promise.resolve();
      }
      if (message.author?.id && message.author.id === selfId()) {
        return Promise.resolve();
      }

      queue = queue.then(() => forward(message));
      return queue;
    },
  };
}
