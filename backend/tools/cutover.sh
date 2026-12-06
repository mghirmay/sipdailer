#!/usr/bin/env bash
# Phase 5 cutover: MagnusBilling → sinitPHONE. Run ON THE SERVER as root, at a quiet time, from a copy
# of this repo's backend/ and webAPI/ directories (e.g. /root/sinitphone/backend/tools/cutover.sh).
#   bash cutover.sh [--yes]
# Takes ~1 minute. Rollback: bash rollback.sh <backup dir printed below>.
set -euo pipefail

SRC="$(cd "$(dirname "$0")/.." && pwd)"          # backend/
WEBSRC="${WEBAPI_SRC:-$SRC/../webAPI}"
ETC=/etc/asterisk
WEB=/var/www/html/webAPI
LIB=/opt/sinitphone
STAMP="$(date +%Y%m%d-%H%M%S)"
BK="/root/backups/cutover-$STAMP"
ast() { asterisk -rx "$1"; }
die() { echo "ABORT: $*" >&2; exit 1; }

# ------------------------------------------------------------------ preflight (changes nothing)
echo "== Preflight"
[[ $EUID -eq 0 ]] || die "run as root"
[[ -r /etc/sinitphone/config.php ]] || die "/etc/sinitphone/config.php missing"
[[ -x /var/lib/asterisk/agi-bin/sinitphone.php ]] || die "AGI not installed (tools/install.sh)"
[[ -f $LIB/lib/bootstrap.php ]] || die "$LIB not installed (tools/install.sh)"
for f in api.php sinitphone_bootstrap.php magnusbillingApi.php admin/index.php; do
  [[ -f $WEBSRC/$f ]] || die "$WEBSRC/$f missing (set WEBAPI_SRC)"
  php -l "$WEBSRC/$f" >/dev/null || die "syntax error in $f"
done
grep -q 'require __DIR__ . '"'"'/api.php'"'"'' "$WEBSRC/magnusbillingApi.php" || die "$WEBSRC/magnusbillingApi.php is not the alias version"
grep -q Asterisk <<< "$(ast "core show version")" || die "Asterisk not reachable"
for inc in sip_magnus_user.conf sip_magnus.conf sip_magnus_register.conf; do
  grep -qE "^#include +\"?$inc\"?" $ETC/sip.conf || die "$ETC/sip.conf has no '#include $inc' (already switched?)"
done
[[ -f $ETC/extensions_sinitphone.conf ]] || die "$ETC/extensions_sinitphone.conf missing (Phase 3)"
grep -q sinitphone.php <<< "$(ast "dialplan show sinitphone-hangup")" || die "dialplan [sinitphone-hangup] not loaded (Phase 3)"
php -r 'require "/opt/sinitphone/lib/bootstrap.php"; exit(sinitphone_db()->query("SELECT v FROM meta WHERE k = '"'"'cutover_at'"'"'")->fetchColumn() === false ? 0 : 1);' \
  || die "sinitphone.meta.cutover_at is already set"

if [[ "${1:-}" != "--yes" ]]; then
  read -r -p "Everything looks ready. Cut over now? Type 'yes': " ok
  [[ "$ok" == "yes" ]] || die "not confirmed"
fi

# ------------------------------------------------------------------ backups
echo "== Backups → $BK"
mkdir -p "$BK"; chmod 700 "$BK"
cp -a $ETC/sip.conf $ETC/extensions.conf "$BK/"
cp -a $WEB/magnusbillingApi.php "$BK/magnusbillingApi.php"
mysqldump --single-transaction mbilling pkg_user pkg_refill | gzip > "$BK/mbilling-users.sql.gz"

# ------------------------------------------------------------------ final migration, then freeze
echo "== Final migration"
php $LIB/migrate/migrate-from-mbilling.php
php -r 'require "/opt/sinitphone/lib/bootstrap.php"; sinitphone_db()->exec("INSERT INTO meta (k, v) VALUES ('"'"'cutover_at'"'"', NOW())");'

# ------------------------------------------------------------------ SIP config + dialplan
echo "== SIP config"
php $LIB/tools/generate-sip-config.php
peers=$(grep -c '^type=friend' $ETC/sip_sinitphone_users.conf || true)
echo "   $peers SIP peers generated"
[[ $peers -gt 0 ]] || die "no SIP peers generated — check sinitphone.sip_accounts (nothing switched yet; run rollback.sh $BK to clear cutover_at)"
sed -i \
  -e 's/^\(#include *"\{0,1\}\)sip_magnus_user\.conf/\1sip_sinitphone_users.conf/' \
  -e 's/^\(#include *"\{0,1\}\)sip_magnus_register\.conf/\1sip_sinitphone_register.conf/' \
  -e 's/^\(#include *"\{0,1\}\)sip_magnus\.conf/\1sip_sinitphone_trunks.conf/' \
  $ETC/sip.conf
grep -q '^#include *"\{0,1\}extensions_sinitphone.conf' $ETC/extensions.conf || echo '#include extensions_sinitphone.conf' >> $ETC/extensions.conf

# ------------------------------------------------------------------ API
echo "== API"
install -m 644 "$WEBSRC/api.php" "$WEBSRC/sinitphone_bootstrap.php" $WEB/
install -d -m 755 $WEB/admin
install -m 644 "$WEBSRC/admin/index.php" $WEB/admin/index.php
install -m 644 "$WEBSRC/magnusbillingApi.php" $WEB/magnusbillingApi.php

# ------------------------------------------------------------------ reload
echo "== Reload Asterisk"
ast "sip reload"
ast "dialplan reload"
sleep 3
ast "sip show registry"
ast "sip show peers" | tail -1

cat <<MSG

Cutover done. Backups: $BK
Now: make test calls (watch asterisk -rvvv for "sinitphone route/bill"), log in to the app and
https://synitlabs.de/webAPI/admin/. Don't use the MagnusBilling UI any more.
Rollback (< 1 min):  bash $SRC/tools/rollback.sh $BK
MSG
