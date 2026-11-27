import { promises as fs } from 'node:fs';
import { investigate, type AgentReply } from './agent.ts';
import { loadConfig, type Member } from './config.ts';
import { investigateGemini } from './gemini.ts';
import { groupPoller, wahaClient } from './waha.ts';
import { mentionsBot, stripMentions, type IncomingMessage } from './whatsapp.ts';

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

const ask = (member: Member, question: string): Promise<AgentReply> => {
  const { gemini, paygridDir, stateFile } = config;
  return gemini
    ? investigateGemini({ gemini, paygridDir }, member, question)
    : withDailyContext(stateFile, (resume) => investigate(config, member, question, resume));
};

/** A tagged message in the group: investigate read-only and answer. Proposals are shown, never run. */
async function handleCoGroup(message: IncomingMessage): Promise<void> {
  const member = config.co.members.get(message.sender);
  if (!member) {
    console.warn(`[co] ignored message from a number not in MEMBERS (ends ${message.sender.slice(-4) || 'unknown'})`);
    return;
  }

  const reply = await ask(member, stripMentions(message.text, botIds));
  console.log(`[co] answered ${member.name}, ok=${reply.ok}`);
  const proposal = reply.proposal
    ? `\n\n📝 Usulan, tidak dijalankan otomatis:\n${reply.proposal.summary}\n${reply.proposal.plan}\nRisiko: ${reply.proposal.risk}`
    : '';
  await waha.send(config.co.groupId, `${member.name}, ${reply.text}${proposal}`);
}

if (!config.co.groupId) {
  try {
    await waha.botIds(); // Says plainly when the session still needs a QR scan.
    const groups = await waha.groups();
    console.log(groups.length
      ? `Isi WA_GROUP_ID di .env dengan salah satu:\n${groups.map((g) => `${g.id}  ${g.name}`).join('\n')}`
      : 'Nomor bot belum ada di grup mana pun.');
  } catch (error) {
    console.error((error as Error).message);
  }
  process.exit(0);
}

const poll = groupPoller(waha, config.co.groupId, (message) => {
  if (mentionsBot(message, botIds, /\bco[\s-]*paygrid\b/i)) jobs(() => handleCoGroup(message));
});

let lastError = '';
async function tick(): Promise<void> {
  try {
    if (botIds.length === 0) {
      botIds = await waha.botIds();
      console.log(`Co PayGrid siap. AI: ${config.gemini ? config.gemini.model : config.model}. Anggota: ${config.co.members.size}.`);
    }
    await poll();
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
