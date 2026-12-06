# Co PayGrid

A read-only DevOps agent for PayGrid, the web app and its Telegram support bot. Through WAHA it answers listed members: in a private chat always, and in one group when tagged or replied to. It thinks with Gemini when `GEMINI_API_KEY` is set, and with the Claude Agent SDK otherwise.

It reads, and shows proposals. The one thing it can do, only with `APPROVALS_ENABLED=true`, is restart the alert bot: a member types `restart bot alert`, an owner answers `approve <code>` in a private chat, and the bot writes the alert bot's restart file. No shell command runs and no AI decides what happens.

## Flow

1. A member tags the bot in the group (for example "@Co PayGrid report kok gagal terkirim?") or replies to one of its messages. Writing its name without a tag does nothing.
2. Every few seconds the bot reads the newest message of the group and of each member's private chat; all other chats are ignored.
3. The agent investigates with read-only tools and answers in the group.

## Feature requests

A member types `request fitur: <what is wanted>`. It is recorded in `features.json` with a code, and the owner receives it privately with a short draft the AI writes from the code. The owner answers `terima <code>`, `tolak <code> <reason>` or `selesai <code>` in private; the requester is told. Anyone listed can ask `daftar request`. No code is changed.

## Tools

| Tool | What it reads |
|---|---|
| `get_bot_status` | `bottele:*` entries in `php artisan schedule:list`, the Telegram webhook state, and ticket and attendance counts from the bot database |
| `get_logs` | The last 4 MB of `storage/logs/laravel.log`, filtered by a word (default `ERROR`) |
| `read_code`, `search_code` | Files under `app`, `bootstrap`, `config`, `database`, `docs`, `resources`, `routes` and `tests` only |
| `get_alert_bot_status` | The status file of the Discord to WhatsApp alert bot (running, counts, latest alert titles) and its WAHA session state |
| `get_paygrid_report` | Totals from the live database through the fixed read-only script `src/report.php`: merchants, top-ups, withdrawals, support tickets, balances, top merchants, agents and users by role. No customer data. Needs `DATA_SSH` (laptop) or `DATA_LOCAL=true`. On the server the app `.env` stays hidden: run `sudo bash deploy/db-readonly-user.sh` once, which creates the MariaDB user `paygrid_co` (SELECT on the listed columns only, 3 connections) and puts its settings in the service `.env` |
| `check_health` | One GET per address in `HEALTH_URLS` (web, mobile pages, `/up`: status and speed), plus the file `WATCH_STATUS_FILE` that `tools/server-watch` writes every 2 minutes: database connections, stuck jobs, Telegram webhook backlog, alert bot |
| `check_merchant_withdrawals` | Why one merchant's withdrawals fail, through the fixed read-only script `src/withdrawals.php`: status counts, failure groups, retry pattern, pending items. Account numbers and owner names are never printed |
| `find_withdrawal_problems` | All merchants, through `src/withdrawal-problems.php`: repeated failures to one destination, merchants where most withdrawals fail, long-pending items. Only when asked |
| `find_transaction` | One top-up or withdrawal by gateway id, reference or RRN, through `src/transaction.php`. No customer or bank account data |
| `propose_action` | Nothing. It records a proposal that is shown in the group |

`.env`, `storage`, `vendor`, keys, `.bak` files and anything outside the app folder are refused before a file is opened. `get_bot_status` reads the bot token from `.env` itself, uses it for the one Telegram request, and never returns it. Tool outputs and replies are redacted for tokens and keys.

## Data sent outside

Questions, code and log lines the tools read are sent to the AI provider. On the free Gemini API, Google may use what is sent to improve its products, including human review. Do not point the bot at real customer or transaction data with a free key.

## Test on a laptop

```bash
npm ci
cp .env.example .env        # fill in GEMINI_API_KEY, WAHA_URL, WAHA_API_KEY, PAYGRID_DIR
npm test
npm run ask -- "jadwal bottele apa saja?"     # no WhatsApp needed
```

Then link WhatsApp:

1. Create the session named in `WAHA_SESSION` in the WAHA dashboard and scan its QR with the bot number (Linked devices, Link a device). Use a separate number, never a personal one: WAHA is not an official WhatsApp API and a number can be banned.
2. Add the bot number to the group.
3. Run `npm start`. With `WA_GROUP_ID` empty it answers private chats only and prints the group ids.
4. Fill `MEMBERS`, and `WA_GROUP_ID` for the group, then restart.

If the bot never answers, look for `ignored message from a number not in MEMBERS` in its output. WhatsApp sometimes hides a sender behind a lid; a sender WAHA cannot resolve is treated as unknown.

On a laptop the tools read the local copy of the code and the local log, not the production server. Each chat remembers its latest six turns for an hour, in memory only (Gemini).

## Install or upgrade on the PayGrid server

The service runs as `copaygrid`, a user without sudo, and systemd makes the whole system read-only for it except `/opt/co-paygrid`.

```bash
mkdir co-paygrid-new && tar -xzf co-paygrid.tar.gz -C co-paygrid-new && cd co-paygrid-new
sudo bash deploy/install.sh     # backs up an old install, installs, runs the tests; does not start
sudo nano /opt/co-paygrid/.env
sudo systemctl enable co-paygrid && sudo systemctl restart co-paygrid
sudo journalctl -u co-paygrid -n 30 --no-pager
```

- Stop any other copy of the bot first: two copies on one WhatsApp session both answer.
- The app's `.env` stays hidden from the service. The data tools use their own read-only database user (`deploy/db-readonly-user.sh`), and the webhook state comes from the server watch.
- Log lines are sent to the AI provider with emails, phone numbers and long numbers hidden. Names and other details are not hidden.
- Turn it off with `sudo systemctl disable --now co-paygrid`. An old version is kept in `/opt/co-paygrid-backup-<time>`.

## Data PayGrid

A second agent in this folder, only for data analysis. Its one tool runs a SELECT, it cannot propose or change anything, and it has no access to code, logs or files. It is not connected to WhatsApp at the moment; use it from a terminal with `npm run ask:data`.

Its real limit is a MariaDB user that can only SELECT the columns in `src/data-schema.ts`, for at most 15 seconds a statement and 2 connections. Passwords, keys, contact details, bank accounts, customer references, gateway payloads, ticket text and the `users` and `sessions` tables are not granted, so MariaDB refuses them whatever the agent is told.

Set it up once. Put `ANALYTICS_DB_PASSWORD` in `.env` first (`openssl rand -hex 24`), then review the SQL before running it:

```bash
npm run --silent data:grants                        # read it
npm run --silent data:grants | sudo mysql           # create the user
```

Rerun after changing `src/data-schema.ts`. A removed column also needs a `REVOKE`, because grants only add.

Check the limit, then ask:

```bash
mysql -u paygrid_analytics -p paygrid -e "SELECT merchant_key FROM merchants LIMIT 1"   # must be denied
npm run ask:data -- "volume sukses 7 hari terakhir per gateway?"
```

## Files

- `state.json`: today's conversation id (Claude only).
