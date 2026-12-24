#!/usr/bin/env bash
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${HRS_RESTORE_CI:-}" == 1 && "${DB_CONNECTION:-}" == mysql && "${DB_DATABASE:-}" == hrs_ci && "${DB_HOST:-}" == 127.0.0.1 && "${HRS_MYSQL_CONTAINER:-}" =~ ^[a-f0-9]{12,64}$ ]]
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
php tests/Support/seed-restore-fixture.php
mysql_ci() {
  docker exec -i -e MYSQL_PWD=ci-only-root "$HRS_MYSQL_CONTAINER" mysql -uroot "$@"
}
dump_ci() {
  docker exec -e MYSQL_PWD=ci-only-root "$HRS_MYSQL_CONTAINER" mysqldump -uroot --single-transaction --skip-comments --skip-dump-date --order-by-primary --skip-lock-tables --no-tablespaces --set-gtid-purged=OFF "$1"
}
dump_ci hrs_ci > "$work/source.sql"
test -s "$work/source.sql"
# Reproduce the source schema defaults explicitly rather than assume server defaults.
read -r charset collation < <(mysql_ci -N -B -e "SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='hrs_ci'")
[[ "$charset" =~ ^[a-zA-Z0-9_]+$ && "$collation" =~ ^[a-zA-Z0-9_]+$ ]]
mysql_ci -e "CREATE DATABASE hrs_restore_ci CHARACTER SET $charset COLLATE $collation"
mysql_ci hrs_restore_ci < "$work/source.sql"
dump_ci hrs_restore_ci > "$work/restored.sql"
count="$(mysql_ci -N -B hrs_restore_ci -e "SELECT COUNT(*) FROM payments p JOIN reservations r ON p.reservation_id=r.id JOIN rooms rm ON r.room_id=rm.id JOIN hotels h ON rm.hotel_id=h.id JOIN users u ON r.user_id=u.id WHERE p.transaction_reference='restore-fixture' AND p.amount=200 AND p.status='paid' AND u.email='restore@example.test'")"
[[ "$count" == 1 ]]
echo 'PASS: restored payment-to-reservation-to-hotel/customer relationship verified.'
# Compare effective column and table metadata independently.
for schema in hrs_ci hrs_restore_ci; do
  mysql_ci -N -B -e "SELECT TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME, GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$schema' ORDER BY TABLE_NAME, ORDINAL_POSITION" > "$work/$schema.columns"
  mysql_ci -N -B -e "SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION, CREATE_OPTIONS, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA='$schema' ORDER BY TABLE_NAME" > "$work/$schema.tables"
done
cmp "$work/hrs_ci.columns" "$work/hrs_restore_ci.columns"
cmp "$work/hrs_ci.tables" "$work/hrs_restore_ci.tables"
python3 tests/Support/compare-restore-dumps.py "$work/source.sql" "$work/restored.sql"
echo 'PASS: effective metadata and normalized full SQL dump match; restored financial relationship verified.'
