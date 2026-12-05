#!/usr/bin/env bash
# Undo the cutover: balances back into mbilling, old SIP includes, MagnusBilling API, reload.
# Run ON THE SERVER as root:  bash rollback.sh /root/backups/cutover-<stamp> [--yes]
set -euo pipefail
BK="${1:?usage: rollback.sh <backup dir from cutover.sh> [--yes]}"
ETC=/etc/asterisk
WEB=/var/www/html/webAPI
LIB=/opt/sinitphone
SRC="$(cd "$(dirname "$0")/.." && pwd)"
[[ -f $BK/sip.conf && -f $BK/magnusbillingApi.php ]] || { echo "not a cutover backup dir: $BK" >&2; exit 1; }

php $LIB/tools/rollback-balances.php
if [[ "${2:-}" != "--yes" ]]; then
  read -r -p "Write these balances to mbilling and switch back to MagnusBilling? Type 'yes': " ok
  [[ "$ok" == "yes" ]] || exit 1
fi
php $LIB/tools/rollback-balances.php --apply

cp -a $ETC/sip.conf "$BK/sip.conf.after-cutover"
cp -a "$BK/sip.conf" $ETC/sip.conf
cp -a "$BK/magnusbillingApi.php" $WEB/magnusbillingApi.php
asterisk -rx "sip reload"
asterisk -rx "dialplan reload"
# MagnusBilling is the source again: the next migration (and a later cutover) may overwrite balances.
php -r 'require "/opt/sinitphone/lib/bootstrap.php"; sinitphone_db()->exec("DELETE FROM meta WHERE k = '"'"'cutover_at'"'"'");'
sleep 3
asterisk -rx "sip show registry"
echo "Rolled back to MagnusBilling. Calls made meanwhile stay in sinitphone.calls (not in mbilling)."
