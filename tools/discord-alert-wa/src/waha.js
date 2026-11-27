const REQUEST_TIMEOUT_MS = 15_000;

const defaultSleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * Sends one text to every recipient. Each one is retried on its own, and one failing recipient never stops
 * the others; if any of them failed, one error naming them is thrown at the end.
 */
export async function sendWhatsApp(text, config, options = {}) {
  const results = [];
  const failures = [];

  for (const chatId of config.waTargets) {
    try {
      results.push(await sendToChat(chatId, text, config, options));
    } catch (error) {
      failures.push(`${chatId}: ${error.message}`);
    }
  }

  if (failures.length > 0) {
    throw new Error(`Gagal ke ${failures.length} dari ${config.waTargets.length} tujuan. ${failures.join(' | ')}`);
  }

  return results;
}

/**
 * Sends one text to one chat through WAHA (POST /api/sendText).
 * Any non-2xx answer is a failure and is retried with a growing wait; after the last attempt the error is
 * thrown for the caller to log. Errors never include the API key.
 */
async function sendToChat(chatId, text, config, { fetchImpl = fetch, sleep = defaultSleep, logger = console } = {}) {
  const attempts = config.retries + 1;
  let lastError;

  for (let attempt = 1; attempt <= attempts; attempt += 1) {
    try {
      const response = await fetchImpl(`${config.wahaUrl}/api/sendText`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Api-Key': config.wahaApiKey },
        body: JSON.stringify({ session: config.wahaSession, chatId, text }),
        signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS),
      });

      const raw = await response.text();
      if (response.ok) {
        try {
          return JSON.parse(raw);
        } catch {
          return { raw };
        }
      }

      throw new Error(`WAHA menolak (HTTP ${response.status}): ${raw.slice(0, 200)}`);
    } catch (error) {
      lastError = error;
      logger.warn(`Kirim WA gagal, percobaan ${attempt}/${attempts}: ${error.message}`);

      if (attempt < attempts) {
        await sleep(config.retryDelayMs * attempt);
      }
    }
  }

  throw lastError;
}
