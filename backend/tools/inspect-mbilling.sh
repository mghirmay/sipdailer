#!/usr/bin/env bash
# Prints the columns of the mbilling tables the migration reads, plus a few sanity counts, so the
# assumptions in migrate/migrate-from-mbilling.php (and tests/fixtures/mbilling-fixture.sql) can be checked
# against the real MagnusBilling schema. Run ON THE SERVER as root:  bash inspect-mbilling.sh
set -euo pipefail
DB="${1:-mbilling}"
for t in pkg_user pkg_group_user pkg_sip pkg_trunk pkg_prefix pkg_rate pkg_cdr pkg_refill pkg_plan; do
  echo "== $t"
  mysql -N -e "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION SEPARATOR ', ')
               FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$DB' AND TABLE_NAME='$t'"
done
echo "== counts"
mysql -t "$DB" -e "
  SELECT (SELECT COUNT(*) FROM pkg_user) users, (SELECT COUNT(*) FROM pkg_sip) sip,
         (SELECT COUNT(*) FROM pkg_cdr) cdr, (SELECT COUNT(*) FROM pkg_refill) refills,
         (SELECT SUM(credit) FROM pkg_user) credit_total;
  SELECT id_plan, COUNT(*) users FROM pkg_user GROUP BY id_plan;
  SELECT r.id, p.prefix, p.destination, r.rateinitial, r.initblock, r.billingblock, r.id_plan
    FROM pkg_rate r JOIN pkg_prefix p ON p.id = r.id_prefix ORDER BY r.id_plan, p.prefix;
  SELECT payment, COUNT(*) FROM pkg_refill GROUP BY payment;
  SELECT terminatecauseid, COUNT(*) FROM pkg_cdr GROUP BY terminatecauseid;"
