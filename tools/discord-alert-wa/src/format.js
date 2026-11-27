const TIME_ZONE = 'Asia/Jakarta';
// WhatsApp accepts about 4096 characters; keep room for the header and the time line.
const MAX_BODY_LENGTH = 3500;

/** "20/11/2026 01:44:03 WIB" */
export function formatWib(date) {
  const parts = Object.fromEntries(
    new Intl.DateTimeFormat('id-ID', {
      timeZone: TIME_ZONE,
      day: '2-digit',
      month: '2-digit',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
      hourCycle: 'h23',
    })
      .formatToParts(date)
      .map(({ type, value }) => [type, value]),
  );

  return `${parts.day}/${parts.month}/${parts.year} ${parts.hour}:${parts.minute}:${parts.second} WIB`;
}

/** Discord markdown to WhatsApp: **bold** becomes *bold*, code marks and link syntax are flattened. */
export function toWhatsAppText(text) {
  return String(text ?? '')
    .replace(/```[a-z]*\n?/gi, '')
    .replace(/`([^`]*)`/g, '$1')
    .replace(/\*\*(.+?)\*\*/g, '*$1*')
    .replace(/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/g, '$1 ($2)')
    .replace(/\n{3,}/g, '\n\n')
    .trim();
}

/** Title, description and fields of one embed, as plain text. */
export function embedToText(embed) {
  const head = [embed.title && `*${toWhatsAppText(embed.title)}*`, embed.description && toWhatsAppText(embed.description)]
    .filter(Boolean)
    .join('\n');

  const fields = (embed.fields ?? []).map((field) => {
    const name = toWhatsAppText(field.name);
    const value = toWhatsAppText(field.value);
    return value.includes('\n') ? `*${name}*\n${value}` : `*${name}*: ${value}`;
  });

  return [head, fields.join('\n')].filter(Boolean).join('\n\n');
}

/** Everything readable in a Discord message: its text, every embed, and a note about attachments. */
export function messageToAlertText(message) {
  const blocks = [];

  const content = toWhatsAppText(message.cleanContent ?? message.content);
  if (content) {
    blocks.push(content);
  }

  for (const embed of message.embeds ?? []) {
    const text = embedToText(embed);
    if (text) {
      blocks.push(text);
    }
  }

  const files = message.attachments?.size ?? 0;
  if (files > 0) {
    blocks.push(`📎 ${files} lampiran (lihat di Discord)`);
  }

  return blocks.join('\n\n');
}

/**
 * A label that says whether the client IP in the alert is on the known list. One unknown IP is enough to
 * mark the alert unknown. Empty when there is no list or the alert names no IP.
 */
export function ipLabel(body, knownIps = []) {
  const ips = [...body.matchAll(/IP Address[*:\s]*([0-9a-f.:]+)/gi)].map((match) => match[1].toLowerCase());
  if (knownIps.length === 0 || ips.length === 0) {
    return '';
  }
  return ips.every((ip) => knownIps.includes(ip)) ? '✅ IP dikenal' : '⚠️ IP TIDAK DIKENAL';
}

/** The WhatsApp message: header (with the Discord channel it came from, when known), the IP label, the alert, and the time in WIB. */
export function buildWaMessage(body, date = new Date(), channelName = '', label = '') {
  const trimmed = body.length > MAX_BODY_LENGTH ? `${body.slice(0, MAX_BODY_LENGTH)}…` : body;
  const title = channelName ? `🚨 ALERT · #${channelName}` : '🚨 ALERT';
  const header = label ? `${title}\n${label}` : title;

  return `${header}\n\n${trimmed}\n\n🕒 ${formatWib(date)}`;
}
