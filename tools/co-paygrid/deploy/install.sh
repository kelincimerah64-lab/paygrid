#!/usr/bin/env bash
# Installs or upgrades Co PayGrid on the PayGrid server, as a user without sudo.
# Run from the unpacked package:   sudo bash deploy/install.sh
# It does not start the service.
set -euo pipefail

DEST=/opt/co-paygrid
APP=/var/www/paygrid
SRC="$(cd "$(dirname "$0")/.." && pwd)"
BACKUP="/opt/co-paygrid-backup-$(date +%Y%m%d-%H%M%S)"

[ "$(id -u)" = 0 ] || { echo "Jalankan dengan sudo." >&2; exit 1; }
[ "$SRC" != "$DEST" ] || { echo "Jalankan dari folder paket, bukan dari $DEST." >&2; exit 1; }
command -v node >/dev/null && command -v npm >/dev/null || { echo "node dan npm wajib ada." >&2; exit 1; }
[ -d "$APP" ] || { echo "Folder aplikasi $APP tidak ada." >&2; exit 1; }

echo "== Menghentikan service lama (kalau ada)"
systemctl stop co-paygrid 2>/dev/null || true

echo "== User copaygrid"
id copaygrid >/dev/null 2>&1 || useradd --system --create-home --home-dir "$DEST" --shell /sbin/nologin copaygrid
# The old instructions added the user to "apache", which can write to the app folder. The bot only reads.
if id -nG copaygrid | grep -qw apache; then gpasswd -d copaygrid apache; fi

if [ -d "$DEST/src" ]; then
  echo "== Cadangan versi lama ke $BACKUP"
  mkdir -m 700 "$BACKUP"
  for item in src test package.json package-lock.json tsconfig.json .env .env.example README.md; do
    [ -e "$DEST/$item" ] && cp -a "$DEST/$item" "$BACKUP/"
  done
  rm -rf "$DEST/src" "$DEST/test"
fi

echo "== Menyalin file baru"
mkdir -p "$DEST"
cp -r "$SRC/src" "$SRC/test" "$SRC/knowledge" "$SRC/package.json" "$SRC/package-lock.json" "$SRC/tsconfig.json" "$SRC/.env.example" "$SRC/README.md" "$DEST/"

# Keep an existing .env and add the settings it does not have yet.
[ -f "$DEST/.env" ] || cp "$SRC/.env.example" "$DEST/.env"
while IFS= read -r line; do
  key="${line%%=*}"
  grep -q "^$key=" "$DEST/.env" || printf '%s\n' "$line" >> "$DEST/.env"
done < <(grep -E '^[A-Z_]+=' "$SRC/.env.example")
chown -R copaygrid:copaygrid "$DEST"
chmod 700 "$DEST"
chmod 600 "$DEST/.env"

echo "== Memasang dependensi dan menjalankan tes"
runuser -u copaygrid -- env HOME="$DEST" bash -c "cd '$DEST' && npm ci --no-audit --no-fund && npm test"

echo "== Cek akses baca log"
if runuser -u copaygrid -- test -r "$APP/storage/logs/laravel.log"; then
  echo "log bisa dibaca"
else
  echo "PERINGATAN: copaygrid tidak bisa membaca $APP/storage/logs/laravel.log"
fi

install -m 644 "$SRC/deploy/co-paygrid.service" /etc/systemd/system/co-paygrid.service
systemctl daemon-reload

cat <<EOF

Selesai dipasang. Service belum dijalankan.
1. Matikan bot di laptop dulu, supaya pesan tidak dibalas dua kali.
2. Isi:    sudo nano $DEST/.env    (GEMINI_API_KEY, WAHA_URL, WAHA_API_KEY, WAHA_SESSION, MEMBERS, WA_GROUP_ID)
           Pastikan PAYGRID_DIR=$APP dan LOCAL_TEST tidak diisi true.
3. Jalankan: sudo systemctl enable co-paygrid && sudo systemctl restart co-paygrid
4. Cek:      sudo journalctl -u co-paygrid -n 30 --no-pager
Mematikan:   sudo systemctl disable --now co-paygrid
EOF
