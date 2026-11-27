// Keeps the bot running where there is no pm2 or systemd: starts it again whenever it exits.
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const bot = fileURLToPath(new URL('../src/index.js', import.meta.url));
const DELAY_MS = 5_000;

function start() {
  spawn(process.execPath, [bot], { stdio: 'inherit' }).on('exit', (code) => {
    console.log(`Bot berhenti (kode ${code}), dinyalakan lagi dalam ${DELAY_MS / 1000} detik.`);
    setTimeout(start, DELAY_MS);
  });
}

start();
