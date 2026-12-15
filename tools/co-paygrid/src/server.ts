import { promises as fs } from 'node:fs';
import { restartAlertBot } from './actions.ts';
import { investigate, type AgentReply } from './agent.ts';
import { createApprovals } from './approvals.ts';
import { createMemory, toWhatsApp } from './chat.ts';
import { loadConfig, type Member } from './config.ts';
import { dailyDigest } from './digest.ts';
import { createFeatureRequests, FeatureStore } from './features.ts';
import { investigateGemini } from './gemini.ts';
import { maskPersonal, redact } from './guard.ts';
import { investigateLlm } from './llm.ts';
import { reminders } from './reminder.ts';
import { RequestStore } from './requests.ts';
import { recordBalance } from './saldo.ts';
import { chatPoller, wahaClient } from './waha.ts';
import { webhookServer } from './webhook.ts';
import { addressedToBot, stripMentions, type DownloadedImage, type IncomingMessage } from './whatsapp.ts';

const POLL_MS = 4_000;
const config = loadConfig();
const waha = wahaClient(config.waha);
let botIds: string[] = [];

const queue = () => {
  let tail = Promise.resolve();
  // One job at a time, in arrival order, so two runs of the bot never overlap.
  return (job: () => Promise<void>) => {
    tail = tail.then(job).catch((error) => console.error('job failed', (error as Error).message));
  };
};
const jobs = queue();

/** Claude answers with the day's conversation, so the bot keeps context within a day without growing forever. */
async function withDailyContext(stateFile: string, answer: (resume?: string) => Promise<AgentReply>): Promise<AgentReply> {
  const today = new Date().toLocaleDateString('sv-SE', { timeZone: 'Asia/Jakarta' });
  const state: { date?: string; sessionId?: string } = await fs.readFile(stateFile, 'utf8').then(JSON.parse).catch(() => ({}));
  const reply = await answer(state.date === today ? state.sessionId : undefined);
  await fs.writeFile(stateFile, JSON.stringify({ date: today, sessionId: reply.sessionId }));
  return reply;
}

// Gemini has no sessions of its own: the latest turns of each chat are sent along.
const memory = createMemory();

const ask = (chat: string, member: Member, question: string, images: DownloadedImage[] = []): Promise<AgentReply> => {
  const { llm, gemini, paygridDir, localTest, stateFile } = config;
  if (llm) return investigateLlm({ llm, paygridDir, localTest, history: memory.get(chat), images }, member, question);
  return gemini
    ? investigateGemini({ gemini, paygridDir, localTest, history: memory.get(chat) }, member, question)
    : withDailyContext(stateFile, (resume) => investigate(config, member, question, resume));
};

const owners = [...config.co.members].filter(([, member]) => member.role === 'pemilik').map(([phone]) => phone);

// Recorded and decided by command; the AI only writes a read-only draft for the owner.
const features = createFeatureRequests({
  store: new FeatureStore(config.featuresFile),
  owners,
  send: waha.send,
  draft: async (wanted, member) => {
    const reply = await ask(`draft:${Date.now()}`, member, `Susun draf singkat untuk permintaan fitur PayGrid berikut. Cek dulu kodenya.
Tulis tiga bagian: "Sudah ada" (apa yang sudah ada di kode), "Kemungkinan diubah" (file atau halaman), dan "Perlu ditanyakan". Paling banyak 12 baris. Jangan memanggil propose_action.
Permintaan: "${wanted}"`);
    if (!reply.ok) throw new Error('draft failed');
    return toWhatsApp(reply.text);
  },
});

// Off by default. The only action is a restart of the alert bot, after an owner approves it.
const approvals = config.approvalsEnabled
  ? createApprovals({
      store: new RequestStore(config.requestsFile),
      owners,
      send: waha.send,
      run: (code) => restartAlertBot(code),
    })
  : null;

/** A message meant for the bot: investigate read-only and answer in the same chat. Proposals are shown, never run. */
async function answer(message: IncomingMessage): Promise<void> {
  const member = config.co.members.get(message.sender);
  if (!member) {
    console.warn(`[co] ignored message from a number not in MEMBERS (ends ${message.sender.slice(-4) || 'unknown'})`);
    return;
  }

  const text = stripMentions(message.text, botIds);
  if (await features(message, member, text)) {
    console.log(`[co] feature request command from ${member.name}`);
    return;
  }
  if (approvals && (await approvals(message, member, text))) {
    console.log(`[co] approval command from ${member.name}`);
    return;
  }

  // A reply may point at an older message than the memory holds, so it carries the text it answers.
  const quoted = message.quotedText ? `(Membalas pesan ini: "${message.quotedText.slice(0, 1500)}")\n` : '';
  await waha.typing(message.chat, true);
  let reply: AgentReply;
  let seen = 0;
  try {
    // A picture (mostly a screenshot) goes to the local model with the question. If it cannot be had or read, the model is told so.
    const image = message.image ? await message.image().catch(() => null) : null;
    const readable = Boolean(image && config.llm);
    seen = readable ? 1 : 0;
    const note = !message.image || readable ? '' : `\n(Pengirim melampirkan gambar, tetapi ${image ? 'AI yang aktif tidak bisa membaca gambar' : 'gambarnya tidak bisa diambil'}.)`;
    const question = text || (message.image ? 'Tolong baca gambar ini dan jelaskan isinya.' : text);
    reply = await ask(message.chat, member, quoted + question + note, image && readable ? [image] : []);
  } finally {
    await waha.typing(message.chat, false);
  }
  // The question and the answer go in the log too (cut short, phone numbers and secrets hidden), so a wrong answer can be traced.
  const preview = (value: string) => maskPersonal(redact(value)).replace(/\s+/g, ' ').slice(0, 300);
  console.log(`[co] answered ${member.name}, ok=${reply.ok}${message.image ? `, gambar=${seen ? 'dibaca' : 'tidak terbaca'}` : ''}, tanya="${preview(text)}" jawab="${preview(reply.text)}"`);
  // The picture itself is not kept: the history only notes that there was one.
  if (reply.ok) memory.add(message.chat, `Pengirim: ${member.name}\nPesan: ${text}${seen ? ' [melampirkan gambar]' : ''}`, reply.text);
  const proposal = reply.proposal
    ? `\n\n📝 Usulan, tidak dijalankan otomatis:\n${reply.proposal.summary}\n${reply.proposal.plan}\nRisiko: ${reply.proposal.risk}`
    : '';
  const answerText = toWhatsApp(reply.text + proposal);
  if (!message.chat.endsWith('@g.us')) {
    await waha.send(message.chat, answerText);
    return;
  }
  // In the group the answer quotes the question and tags who asked.
  await waha.send(message.chat, `@${message.sender} ${answerText}`, message.id, [`${message.sender}@c.us`]);
}

// The chats the bot reads, and where it answers: the group, and each member's private chat. All others are ignored.
const allowed = new Map<string, string>();
const poll = chatPoller(waha, allowed, (message) => {
  // The balance groups are only read: whatever is written there, even a tag, the bot never answers in them.
  if (config.saldo?.groupIds.includes(message.chat)) {
    const saldo = config.saldo;
    jobs(async () => {
      if (await recordBalance(message, saldo)) console.log(`[co] balance report from ${message.senderName || 'unknown'} sent to PayGrid`);
    });
    return;
  }
  if (addressedToBot(message, botIds)) jobs(() => answer(message));
});

// The only thing the bot writes in the balance groups: a timed reminder. Nobody is answered there.
if (config.saldo && config.saldoReminder.times.length) {
  const { times, text } = config.saldoReminder;
  const remind = reminders({ times, text, groupIds: config.saldo.groupIds, send: waha.send });
  setInterval(() => void remind(), 20_000);
  console.log(`[reminder] ${times.join(', ')} WIB to ${config.saldo.groupIds.length} balance groups`);
}

// The daily summary of the Telegram group chats goes to one private chat, never to a group.
if (config.digest && config.saldo && config.llm) {
  const { to, time } = config.digest;
  const { saldo } = config;
  const settings = { paygrid: { url: saldo.url, token: saldo.token }, llm: config.digest.llm ?? config.llm };
  const send = reminders({ times: [time], text: () => dailyDigest(settings), groupIds: to.map((phone) => `${phone}@c.us`), send: waha.send });
  setInterval(() => void send(), 20_000);
  console.log(`[digest] ${time} WIB to ${to.map((phone) => `...${phone.slice(-4)}`).join(', ')}`);
}

if (config.webhook) {
  webhookServer({ ...config.webhook, session: config.waha.session, deliver: poll.deliver });
  console.log(`[webhook] listening on 127.0.0.1:${config.webhook.port}`);
}

/** Waits for a WORKING session, then finds the chat id of every member. */
async function connect(): Promise<void> {
  const ids = await waha.botIds();
  const { groupId, members } = config.co;
  if (groupId) {
    allowed.set(groupId, groupId);
  } else {
    const groups = await waha.groups();
    console.log(groups.length
      ? `WA_GROUP_ID kosong, jadi hanya japri. Grup nomor bot:\n${groups.map((g) => `${g.id}  ${g.name}`).join('\n')}`
      : 'WA_GROUP_ID kosong dan nomor bot belum ada di grup mana pun, jadi hanya japri.');
  }
  for (const id of config.saldo?.groupIds ?? []) allowed.set(id, id);
  for (const phone of members.keys()) {
    const privateChat = `${phone}@c.us`;
    allowed.set(await waha.learn(phone), privateChat);
    allowed.set(privateChat, privateChat);
  }
  botIds = ids;
  console.log(`Co PayGrid siap. AI: ${config.llm ? `${config.llm.model} (lokal)` : config.gemini ? config.gemini.model : config.model}. Anggota: ${members.size}.`);
}

let lastError = '';
async function tick(): Promise<void> {
  try {
    if (botIds.length === 0) await connect();
    await poll();
    if (lastError) console.log('[waha] tersambung lagi');
    lastError = '';
  } catch (error) {
    // Say each problem once, not every few seconds.
    const message = (error as Error).message;
    if (message !== lastError) console.error('[waha]', message);
    lastError = message;
  }
  setTimeout(() => void tick(), POLL_MS);
}
await tick();
