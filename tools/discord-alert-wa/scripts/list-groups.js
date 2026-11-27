// Lists the WhatsApp groups the WAHA session is a member of, to find WA_GROUP_ID. Read only: sends nothing.
// Needs WAHA_URL and WAHA_API_KEY (and WAHA_SESSION, default "default"). Run: npm run groups
import { loadConfig } from '../src/config.js';

let config;
try {
  config = loadConfig(process.env, ['WAHA_URL', 'WAHA_API_KEY']);
} catch (error) {
  console.error(error.message);
  process.exit(1);
}

try {
  const response = await fetch(`${config.wahaUrl}/api/${encodeURIComponent(config.wahaSession)}/groups`, {
    headers: { 'X-Api-Key': config.wahaApiKey },
    signal: AbortSignal.timeout(20_000),
  });
  const raw = await response.text();
  if (!response.ok) {
    throw new Error(`WAHA menjawab HTTP ${response.status}: ${raw.slice(0, 200)}`);
  }

  const data = JSON.parse(raw);
  const groups = Array.isArray(data) ? data : Object.values(data ?? {});
  if (groups.length === 0) {
    console.log(`Sesi "${config.wahaSession}" belum ada di grup mana pun.`);
  }
  for (const group of groups) {
    const id = typeof group.id === 'string' ? group.id : group.id?._serialized;
    console.log(`${id}  |  ${group.name ?? group.subject ?? '(tanpa nama)'}`);
  }
} catch (error) {
  console.error(`GAGAL: ${error.message}`);
  process.exit(1);
}
