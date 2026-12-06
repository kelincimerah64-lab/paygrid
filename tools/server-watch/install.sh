#!/usr/bin/env bash
# Installs or upgrades the server watch. Run from the unpacked folder:
#   sudo bash install.sh
set -euo pipefail

SRC="$(cd "$(dirname "$0")" && pwd)"
[ "$(id -u)" = 0 ] || { echo "Jalankan dengan sudo." >&2; exit 1; }
for tool in curl jq mysql systemctl; do command -v "$tool" >/dev/null || { echo "$tool wajib ada." >&2; exit 1; }; done

mkdir -p /opt/server-watch
sed 's/\r$//' "$SRC/watch.sh" > /opt/server-watch/watch.sh
chown root:root /opt/server-watch/watch.sh
chmod 755 /opt/server-watch/watch.sh
bash -n /opt/server-watch/watch.sh

install -m 644 "$SRC/server-watch.service" /etc/systemd/system/server-watch.service
install -m 644 "$SRC/server-watch.timer" /etc/systemd/system/server-watch.timer
systemctl daemon-reload

echo "== Tes kirim WhatsApp"
/opt/server-watch/watch.sh --test && echo "Pesan [TES] terkirim."

systemctl enable --now server-watch.timer
systemctl start server-watch.service
journalctl -u server-watch.service -n 3 --no-pager -o cat
echo "Log:     sudo journalctl -u server-watch -n 20 --no-pager"
echo "Matikan: sudo systemctl disable --now server-watch.timer"
