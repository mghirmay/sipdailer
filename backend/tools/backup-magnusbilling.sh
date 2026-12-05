#!/usr/bin/env bash
# Phase 0 backup of everything MagnusBilling-related on synitlabs.de. Run ON THE SERVER as root:
#   bash backup-magnusbilling.sh [/root/backups]
# Then copy the result off the server, e.g. from your machine:
#   scp root@synitlabs.de:/root/backups/mbilling-<stamp>.tar.gz ~/Backups/
set -euo pipefail

DEST="${1:-/root/backups}"
STAMP="$(date +%Y%m%d-%H%M%S)"
WORK="$DEST/mbilling-$STAMP"
mkdir -p "$WORK"
chmod 700 "$DEST" "$WORK"

echo "== mysqldump mbilling"
# --single-transaction: consistent InnoDB snapshot without locking calls in progress.
mysqldump --single-transaction --routines --triggers --events mbilling | gzip > "$WORK/mbilling.sql.gz"

echo "== /etc/asterisk"
tar -czf "$WORK/etc-asterisk.tar.gz" -C / etc/asterisk

echo "== /var/www/html/mbilling"
tar -czf "$WORK/www-mbilling.tar.gz" -C / var/www/html/mbilling

echo "== /var/www/html/webAPI"
tar -czf "$WORK/www-webAPI.tar.gz" -C / var/www/html/webAPI

echo "== crontab"
crontab -l > "$WORK/root-crontab.txt" 2>/dev/null || true

( cd "$WORK" && sha256sum ./* > SHA256SUMS )
tar -czf "$DEST/mbilling-$STAMP.tar.gz" -C "$DEST" "mbilling-$STAMP"
rm -rf "$WORK"
ls -lh "$DEST/mbilling-$STAMP.tar.gz"
echo "Done. Copy it off the server now (scp), it contains passwords."
