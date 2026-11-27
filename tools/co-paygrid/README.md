# Co PayGrid

A read-only DevOps agent for the PayGrid Telegram support bot. It answers in one WhatsApp group, through WAHA, when a listed member tags it or writes its name. It thinks with Gemini when `GEMINI_API_KEY` is set, and with the Claude Agent SDK otherwise.

It changes nothing. When something needs fixing, it shows a proposal in the group; running proposals is not connected at the moment.

## Flow

1. A member writes in the group, for example "Co PayGrid, report kok gagal terkirim?".
2. The bot reads the group through WAHA every few seconds and picks up the message.
3. The agent investigates with read-only tools and answers in the group.

## Tools

| Tool | What it reads |
|---|---|
| `get_bot_status` | `bottele:*` entries in `php artisan schedule:list`, the Telegram webhook state, and ticket and attendance counts from the bot database |
| `get_logs` | The last 4 MB of `storage/logs/laravel.log`, filtered by a word (default `bottele`) |
| `read_code`, `search_code` | Files under `app`, `bootstrap`, `config`, `database`, `docs`, `resources`, `routes` and `tests` only |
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
3. Run `npm start` with `WA_GROUP_ID` empty. It prints the group ids and stops.
4. Fill `WA_GROUP_ID` and `MEMBERS`, then run `npm start` again.

If the bot never answers, look for `ignored message from a number not in MEMBERS` in its output. WhatsApp sometimes hides a sender behind a lid; a sender WAHA cannot resolve is treated as unknown.

On a laptop the tools read the local copy of the code and the local log, not the production server, and each question starts without memory of earlier ones (Gemini only).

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
