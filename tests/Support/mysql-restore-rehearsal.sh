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
mysql_ci -e 'CREATE DATABASE hrs_restore_ci'
mysql_ci hrs_restore_ci < "$work/source.sql"
dump_ci hrs_restore_ci > "$work/restored.sql"
cmp "$work/source.sql" "$work/restored.sql"
count="$(mysql_ci -N -B hrs_restore_ci -e "SELECT COUNT(*) FROM payments p JOIN reservations r ON p.reservation_id=r.id JOIN rooms rm ON r.room_id=rm.id JOIN hotels h ON rm.hotel_id=h.id JOIN users u ON r.user_id=u.id WHERE p.transaction_reference='restore-fixture' AND p.amount=200 AND p.status='paid' AND u.email='restore@example.test'")"
[[ "$count" == 1 ]]
echo 'PASS: logical schema/data dump matches and restored financial relationship verified.'
