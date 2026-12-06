#!/usr/bin/env bash
# Server watch: sends a WhatsApp alert when the PayGrid server shows the problems behind the 29/11 incident.
# It does not use the PayGrid app or its database queries, so it keeps working when those are stuck.
# Run every 2 minutes by server-watch.timer, as root (root has the MySQL connection that is kept free when it is full).
#   watch.sh          normal run
#   watch.sh --test   send one [TES] message and stop
set -u

ALERT_ENV=${ALERT_ENV:-/opt/discord-alert-wa/.env}   # WAHA address, key, session and recipients, same as the alert bot
WATCH_ENV=${WATCH_ENV:-/opt/server-watch/watch.env} # optional: WAHA_SESSION and WA_GROUP_ID for this watch only
APP_ENV=${APP_ENV:-/var/www/paygrid/.env}          # the Telegram bot token
STATE_DIR=${STATE_DIR:-${STATE_DIRECTORY:-/var/lib/server-watch}}
DRY_RUN=${DRY_RUN:-0}
STRIKES_NEEDED=${STRIKES_NEEDED:-2}    # bad runs in a row before the first alert (about 4 minutes)
REPEAT_SECONDS=${REPEAT_SECONDS:-1800} # repeat an alert that still holds
DB_PERCENT=${DB_PERCENT:-70}           # database connections, percent of max_connections
MAX_STUCK=${MAX_STUCK:-3}              # copies of tickets:auto-create-pending at once
MAX_PENDING=${MAX_PENDING:-20}         # Telegram updates waiting for the webhook
ERROR_WINDOW=${ERROR_WINDOW:-900}      # a webhook error older than this (seconds) no longer counts

mkdir -p "$STATE_DIR"

val() { grep -m1 "^$2=" "$1" 2>/dev/null | cut -d= -f2- | tr -d '"\r'; }
now() { date +%s; }
stamp() { TZ=Asia/Jakarta date '+%d/%m/%Y %H:%M:%S WIB'; }

# One message to every recipient in WA_GROUP_ID. The API key goes through a private temp file, never the command line.
send() {
  local text=$1
  if [ "$DRY_RUN" = 1 ]; then printf '[kirim] %s\n' "$text"; return 0; fi

  local url key session targets cfg body target chat ok=1
  url=$(val "$ALERT_ENV" WAHA_URL); key=$(val "$ALERT_ENV" WAHA_API_KEY)
  # The watch sends from its own WhatsApp session and to its own recipients when /opt/server-watch/watch.env sets them,
  # so the Discord alert number stays for Discord alerts only.
  session=$(val "$WATCH_ENV" WAHA_SESSION); session=${session:-$(val "$ALERT_ENV" WAHA_SESSION)}; session=${session:-default}
  targets=$(val "$WATCH_ENV" WA_GROUP_ID); targets=${targets:-$(val "$ALERT_ENV" WA_GROUP_ID)}
  if [ -z "$url" ] || [ -z "$key" ] || [ -z "$targets" ]; then echo "WAHA_URL, WAHA_API_KEY atau WA_GROUP_ID kosong di $ALERT_ENV" >&2; return 1; fi

  cfg=$(mktemp); body=$(mktemp); chmod 600 "$cfg" "$body"
  for target in ${targets//,/ }; do
    case $target in
      *@*) chat=$target ;;
      *) chat="$(printf '%s' "$target" | tr -cd 0-9 | sed 's/^0/62/')@c.us" ;;
    esac
    jq -n --arg s "$session" --arg c "$chat" --arg t "$text" '{session:$s,chatId:$c,text:$t}' > "$body"
    printf 'url = "%s/api/sendText"\nheader = "X-Api-Key: %s"\nheader = "Content-Type: application/json"\ndata-binary = "@%s"\n' "${url%/}" "$key" "$body" > "$cfg"
    curl -sS --fail -m 20 -o /dev/null -K "$cfg" || { echo "gagal kirim ke satu tujuan" >&2; ok=0; }
  done
  rm -f "$cfg" "$body"
  [ "$ok" = 1 ]
}

if [ "${1:-}" = "--test" ]; then
  send "🧪 [TES] Pemantau server PayGrid aktif."$'\n\n'"🕒 $(stamp)"
  exit $?
fi

problems=()
add() { problems+=("$1|$2"); }

# 1. Database connections: the 29/11 incident filled all of them.
conn=${T_DB_CONN:-$(mysql -N -e "show global status like 'Threads_connected'" 2>/dev/null | cut -f2)}
max=${T_DB_MAX:-$(mysql -N -e "select @@max_connections" 2>/dev/null)}
if [ -z "$conn" ] || [ -z "$max" ]; then
  add db "Database tidak bisa dihubungi."
elif [ $((conn * 100)) -ge $((max * DB_PERCENT)) ]; then
  add db "Koneksi database hampir penuh: $conn dari $max."
fi

# 2. Scheduled ticket job piling up: each copy holds one database connection.
stuck=${T_STUCK:-$(pgrep -fc 'tickets:[a]uto-create-pending' || true)}
[ "${stuck:-0}" -gt "$MAX_STUCK" ] && add stuck "Proses tiket otomatis menumpuk: $stuck berjalan bersamaan."

# 3. Telegram webhook: updates waiting, or a recent delivery error.
pending=${T_WEBHOOK_PENDING:-}; err_age=${T_WEBHOOK_ERR_AGE:-}; err_msg=
if [ -z "$pending" ]; then
  token=$(val "$APP_ENV" BOTTELE_TELEGRAM_BOT_TOKEN)
  info=$(printf 'url = "https://api.telegram.org/bot%s/getWebhookInfo"\n' "$token" | curl -sS -m 15 -K - 2>/dev/null)
  if [ -z "$token" ] || ! jq -e '.ok' >/dev/null 2>&1 <<<"$info"; then
    add webhook "Server tidak bisa menghubungi Telegram."
  else
    pending=$(jq -r '.result.pending_update_count // 0' <<<"$info")
    err_date=$(jq -r '.result.last_error_date // 0' <<<"$info")
    [ "$err_date" -gt 0 ] && err_age=$(( $(now) - err_date ))
    err_msg=$(jq -r '.result.last_error_message // ""' <<<"$info" | cut -c1-120)
  fi
fi
if [ -n "$pending" ]; then
  if [ "$pending" -gt "$MAX_PENDING" ]; then
    add webhook "Webhook Telegram macet: $pending pesan tertunda. ${err_msg}"
  elif [ -n "$err_age" ] && [ "$err_age" -lt "$ERROR_WINDOW" ]; then
    add webhook "Webhook Telegram error: ${err_msg:-tanpa keterangan}"
  fi
fi

# 4. The Discord alert bot.
alertbot=${T_ALERTBOT:-$(systemctl is-active discord-alert-wa 2>/dev/null)}
[ "$alertbot" != "active" ] && add alertbot "Bot alert Discord berhenti (status: ${alertbot:-tidak diketahui})."

echo "db=${conn:-?}/${max:-?} stuck=${stuck:-?} webhook_pending=${pending:-?} alertbot=${alertbot:-?} masalah=${#problems[@]}"

# What this run saw, for Co PayGrid (check_health). No secrets: counts, an error text and a service state, readable by everyone.
# The alert bot's own status file is copied too, because its folder is closed to every other user.
num() { case ${1:-} in ''|*[!0-9]*) echo null ;; *) echo "$1" ;; esac; }
keys=""; for p in "${problems[@]}"; do keys+="\"${p%%|*}\","; done
# Free space of the disk the app lives on, so "disk sisa berapa" can be answered. Reported only, no alert.
disk=${T_DISK:-$(df -Pk / 2>/dev/null | awk 'NR==2{gsub("%","",$(NF-1)); print $(NF-2), $(NF-1)}')}
disk_free_mb=; disk_used_pct=
if [ -n "$disk" ]; then disk_free_mb=$(( ${disk% *} / 1024 )); disk_used_pct=${disk#* }; fi
tmp=$(mktemp -p "$STATE_DIR")
printf '{"updatedAt":"%s","db":{"connections":%s,"max":%s},"stuck":%s,"webhook":{"pending":%s,"errorMessage":"%s","errorAgeSeconds":%s},"alertbot":"%s","disk":{"freeMb":%s,"usedPercent":%s},"problems":[%s]}\n' \
  "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$(num "${conn:-}")" "$(num "${max:-}")" "$(num "${stuck:-}")" "$(num "${pending:-}")" \
  "$(printf '%s' "${err_msg:-}" | tr -d '"\\' | tr -d '\n')" "$(num "${err_age:-}")" "${alertbot:-}" \
  "$(num "${disk_free_mb:-}")" "$(num "${disk_used_pct:-}")" "${keys%,}" > "$tmp"
chmod 644 "$tmp"; mv -f "$tmp" "$STATE_DIR/status.json"
if [ -r "${ALERT_STATUS_SRC:-/opt/discord-alert-wa/status.json}" ]; then
  tmp=$(mktemp -p "$STATE_DIR"); cp "${ALERT_STATUS_SRC:-/opt/discord-alert-wa/status.json}" "$tmp"; chmod 644 "$tmp"; mv -f "$tmp" "$STATE_DIR/alertbot-status.json"
fi

declare -A label=([db]="Database" [stuck]="Proses tiket otomatis" [webhook]="Webhook Telegram" [alertbot]="Bot alert Discord")
for key in db stuck webhook alertbot; do
  msg=""
  for p in "${problems[@]}"; do [ "${p%%|*}" = "$key" ] && msg=${p#*|}; done
  strikes_file=$STATE_DIR/$key.strikes; sent_file=$STATE_DIR/$key.sent

  if [ -n "$msg" ]; then
    n=$(( $(cat "$strikes_file" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$strikes_file"
    last=$(cat "$sent_file" 2>/dev/null || echo 0)
    if [ "$n" -ge "$STRIKES_NEEDED" ] && [ $(( $(now) - last )) -ge "$REPEAT_SECONDS" ]; then
      # Only a delivered alert starts the repeat timer, so a failed send is tried again on the next run.
      send "🚨 *SERVER PAYGRID*"$'\n'"$msg"$'\n\n'"🕒 $(stamp)" && now > "$sent_file"
    fi
  else
    if [ -f "$sent_file" ]; then
      send "✅ *SERVER PAYGRID*"$'\n'"${label[$key]} sudah normal."$'\n\n'"🕒 $(stamp)" && rm -f "$sent_file"
    fi
    [ -f "$sent_file" ] || rm -f "$strikes_file"
  fi
done
