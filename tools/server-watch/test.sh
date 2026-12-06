#!/usr/bin/env bash
# Checks watch.sh without a server: every reading is faked and nothing is sent (DRY_RUN). Run: bash test.sh
set -u
cd "$(dirname "$0")"

fail=0
state=$(mktemp -d)
trap 'rm -rf "$state"' EXIT

# run NAME [VAR=value ...]  -> output of one watch.sh run, healthy readings unless overridden
run() {
  env DRY_RUN=1 STATE_DIR="$state" ALERT_ENV=/nonexistent APP_ENV=/nonexistent \
    T_DB_CONN=10 T_DB_MAX=300 T_STUCK=0 T_WEBHOOK_PENDING=0 T_WEBHOOK_ERR_AGE= T_ALERTBOT=active "$@" bash ./watch.sh
}
expect() { # expect "what" "text that must appear" output
  if grep -qF -- "$2" <<<"$3"; then echo "ok   $1"; else echo "FAIL $1"; echo "$3" | sed 's/^/     /'; fail=1; fi
}
expect_not() {
  if grep -qF -- "$2" <<<"$3"; then echo "FAIL $1"; echo "$3" | sed 's/^/     /'; fail=1; else echo "ok   $1"; fi
}

out=$(run); expect_not "healthy server sends nothing" "[kirim]" "$out"

# The 29/11 case: 152 connections. With max 151 it is full; with max 300 it is below 70%.
rm -f "$state"/*
out=$(run T_DB_CONN=152 T_DB_MAX=151); expect_not "first bad run only counts a strike" "[kirim]" "$out"
out=$(run T_DB_CONN=152 T_DB_MAX=151); expect "second bad run alerts" "Koneksi database hampir penuh: 152 dari 151" "$out"
out=$(run T_DB_CONN=152 T_DB_MAX=151); expect_not "same problem is not sent again at once" "[kirim]" "$out"
out=$(run); expect "recovery is announced" "Database sudah normal" "$out"
out=$(run); expect_not "recovery is announced only once" "[kirim]" "$out"

rm -f "$state"/*
out=$(run T_DB_CONN=100 T_DB_MAX=300); expect_not "100 of 300 is fine" "masalah=1" "$out"
out=$(run T_DB_CONN=210 T_DB_MAX=300); expect "210 of 300 counts as a problem" "masalah=1" "$out"

rm -f "$state"/*
run T_STUCK=143 >/dev/null; out=$(run T_STUCK=143); expect "143 stuck jobs alert" "menumpuk: 143" "$out"

rm -f "$state"/*
run T_WEBHOOK_PENDING=50 >/dev/null; out=$(run T_WEBHOOK_PENDING=50); expect "50 waiting updates alert" "50 pesan tertunda" "$out"
rm -f "$state"/*
run T_WEBHOOK_ERR_AGE=60 >/dev/null; out=$(run T_WEBHOOK_ERR_AGE=60); expect "a fresh webhook error alerts" "Webhook Telegram error" "$out"
rm -f "$state"/*
out=$(run T_WEBHOOK_ERR_AGE=86400); expect "an old webhook error is ignored" "masalah=0" "$out"

rm -f "$state"/*
run T_ALERTBOT=failed >/dev/null; out=$(run T_ALERTBOT=failed); expect "stopped alert bot alerts" "Bot alert Discord berhenti (status: failed)" "$out"

# A failed send must not start the repeat timer: the next run tries again.
rm -f "$state"/*
env STATE_DIR="$state" ALERT_ENV=/nonexistent APP_ENV=/nonexistent T_DB_CONN=300 T_DB_MAX=300 T_STUCK=0 T_WEBHOOK_PENDING=0 T_ALERTBOT=active bash ./watch.sh >/dev/null 2>&1
env STATE_DIR="$state" ALERT_ENV=/nonexistent APP_ENV=/nonexistent T_DB_CONN=300 T_DB_MAX=300 T_STUCK=0 T_WEBHOOK_PENDING=0 T_ALERTBOT=active bash ./watch.sh >/dev/null 2>&1
if [ -f "$state/db.sent" ]; then echo "FAIL failed send was recorded as sent"; fail=1; else echo "ok   failed send is retried"; fi

# The status file for Co PayGrid: what this run saw, as JSON, readable by everyone, no secrets.
rm -f "$state"/*
run T_DB_CONN=290 T_DB_MAX=300 T_WEBHOOK_PENDING=7 T_WEBHOOK_ERR_AGE=30 >/dev/null
status=$(cat "$state/status.json")
expect "status file has the connection counts" '"db":{"connections":290,"max":300}' "$status"
expect "status file lists every problem key, a fresh webhook error included" '"problems":["db","webhook"]' "$status"
expect "status file has the webhook backlog and error age" '"pending":7,"errorMessage":"","errorAgeSeconds":30' "$status"
run T_DISK="52428800 63" >/dev/null
expect "status file has the free disk space (50 GB = 51200 MB) and percent used" '"disk":{"freeMb":51200,"usedPercent":63}' "$(cat "$state/status.json")"
if node -e 'JSON.parse(require("fs").readFileSync(process.argv[1], "utf8"))' "$state/status.json" 2>/dev/null; then echo "ok   status file is valid JSON"; else echo "FAIL status file is not valid JSON"; fail=1; fi
if [ "$(stat -c %a "$state/status.json")" = 644 ]; then echo "ok   status file is readable by everyone"; else echo "FAIL status file permissions"; fail=1; fi

[ "$fail" = 0 ] && echo "SEMUA TES LOLOS" || { echo "ADA TES GAGAL"; exit 1; }
