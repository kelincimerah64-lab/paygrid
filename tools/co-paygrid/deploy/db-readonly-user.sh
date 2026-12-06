#!/usr/bin/env bash
# Gives Co PayGrid on the server its own MariaDB user for the data tools, instead of the app's .env (which stays hidden
# from the service). The user can only SELECT the columns the four fixed scripts in src/*.php read, from two
# databases, over at most 3 connections. Run it again to rotate the password. The password is never printed.
#   sudo bash deploy/db-readonly-user.sh
set -euo pipefail

ENV_FILE=/opt/co-paygrid/.env
APP_DB=paygrid
BOT_DB=bottele
USER_NAME=paygrid_co

[ "$(id -u)" = 0 ] || { echo "Jalankan dengan sudo." >&2; exit 1; }
[ -f "$ENV_FILE" ] || { echo "$ENV_FILE tidak ada. Pasang Co PayGrid dulu." >&2; exit 1; }
for tool in mysql openssl python3; do command -v "$tool" >/dev/null || { echo "$tool wajib ada." >&2; exit 1; }; done

PASS=$(openssl rand -hex 24)

# database.table : the columns the scripts read. src/report.php, transaction.php, withdrawals.php, withdrawal-problems.php,
# and the bot counts of get_bot_status.
GRANTS=(
  "$APP_DB.merchants:id,agent_id,name,slug,merchant_type,gateway,is_active,topup_enabled"
  "$APP_DB.topup_requests:id,merchant_id,gateway,channel,status,gateway_status,amount,fee_amount,net_amount,gateway_ref_id,payment_id,transaction_id,rrn,submitted_at,succeeded_at,callback_received_at,expires_at,is_processed,processed_at,checked_by_role"
  "$APP_DB.merchant_withdrawals:merchant_id,gateway,status,amount,net_amount,fee,bank_code,bank_name,account_number,gateway_withdrawal_id,ref_id,gateway_created_at,gateway_completed_at,synced_at,gateway_payload"
  "$APP_DB.support_tickets:merchant_id,status,created_at"
  "$APP_DB.merchant_gateway_balances:merchant_id,gateway,active_balance,pending_balance,synced_at"
  "$APP_DB.agents:id,code,name,is_active"
  "$APP_DB.users:role,is_demo"
  "$BOT_DB.bot_tickets:status,assigned_user_id,created_at"
  "$BOT_DB.bot_attendances:status"
)

sql=""
for host in 127.0.0.1 localhost; do
  sql+="CREATE USER IF NOT EXISTS '$USER_NAME'@'$host' IDENTIFIED BY '$PASS';"$'\n'
  sql+="ALTER USER '$USER_NAME'@'$host' IDENTIFIED BY '$PASS' WITH MAX_USER_CONNECTIONS 3;"$'\n'
  for entry in "${GRANTS[@]}"; do
    sql+="GRANT SELECT (${entry#*:}) ON ${entry%%:*} TO '$USER_NAME'@'$host';"$'\n'
  done
done
sql+="FLUSH PRIVILEGES;"
printf '%s\n' "$sql" | mysql

# The settings the app reads from the environment. The app's own .env is hidden from the service, so Laravel takes them
# from here. The key is a throwaway: it is not the app's key and cannot decrypt anything of the app.
PASS="$PASS" KEY="base64:$(openssl rand -base64 32)" APP_DB="$APP_DB" BOT_DB="$BOT_DB" USER_NAME="$USER_NAME" ENV_FILE="$ENV_FILE" python3 - <<'PY'
import os, pwd

e = os.environ
new = {
    "DATA_LOCAL": "true",
    "APP_ENV": "production", "APP_DEBUG": "false", "APP_KEY": e["KEY"],
    "DB_CONNECTION": "mysql", "DB_HOST": "127.0.0.1", "DB_PORT": "3306",
    "DB_DATABASE": e["APP_DB"], "DB_USERNAME": e["USER_NAME"], "DB_PASSWORD": e["PASS"],
    "BOTTELE_DB_HOST": "127.0.0.1", "BOTTELE_DB_PORT": "3306",
    "BOTTELE_DB_DATABASE": e["BOT_DB"], "BOTTELE_DB_USERNAME": e["USER_NAME"], "BOTTELE_DB_PASSWORD": e["PASS"],
    # The service folder is read-only, so nothing may try to write a log, cache or session file.
    "LOG_CHANNEL": "stderr", "CACHE_STORE": "array", "SESSION_DRIVER": "array", "QUEUE_CONNECTION": "sync",
}
path = e["ENV_FILE"]
kept = [line for line in open(path).read().splitlines() if line.split("=", 1)[0] not in new]
open(path, "w").write("\n".join(kept + [f"{k}={v}" for k, v in new.items()]) + "\n")
owner = pwd.getpwnam("copaygrid")
os.chown(path, owner.pw_uid, owner.pw_gid)
os.chmod(path, 0o600)
PY

echo "User $USER_NAME dibuat atau diperbarui, hanya SELECT pada kolom tertentu, maksimal 3 koneksi."
echo "Pengaturan database dimasukkan ke $ENV_FILE. Mulai ulang: sudo systemctl restart co-paygrid"
echo "Cabut akses: DROP USER '$USER_NAME'@'127.0.0.1', '$USER_NAME'@'localhost';"
