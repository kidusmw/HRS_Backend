#!/usr/bin/env bash
# Use the same MySQL 8 client as the isolated service; preserve Spatie's dump invocation.
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${HRS_ARCHIVE_CI:-}" == 1 && "${DB_DATABASE:-}" == hrs_ci && "${HRS_MYSQL_CONTAINER:-}" =~ ^[a-f0-9]{12,64}$ && -d "${HRS_ARCHIVE_WORK:-/nonexistent}" ]]
if [[ "$#" == 1 && ( "$1" == --version || "$1" == --help ) ]]; then
  exec docker exec "$HRS_MYSQL_CONTAINER" mysqldump "$1"
fi
args=()
defaults=""
remote="/tmp/hrs-archive-client-$$.cnf"
trap 'docker exec "$HRS_MYSQL_CONTAINER" rm -f "$remote" >/dev/null 2>&1 || true' EXIT
for arg in "$@"; do
  case "$arg" in
    --defaults-extra-file=*|--defaults-file=*)
      [[ -z "$defaults" ]]
      defaults="${arg#*=}"
      [[ -f "$defaults" ]]
      docker cp "$defaults" "$HRS_MYSQL_CONTAINER:$remote" >/dev/null
      docker exec "$HRS_MYSQL_CONTAINER" chmod 600 "$remote"
      args+=("${arg%%=*}=$remote")
      ;;
    *) args+=("$arg");;
  esac
done
[[ " ${args[*]} " == *" hrs_ci "* ]]
[[ ! -e "$HRS_ARCHIVE_WORK/source.sql" ]]
# Capture independent canonical reference immediately before actual package dump,
# while the backup record is running and no other application writes occur.
docker exec -e MYSQL_PWD=ci-only-root "$HRS_MYSQL_CONTAINER" mysqldump -uroot --single-transaction --skip-comments --skip-dump-date --order-by-primary --skip-lock-tables --no-tablespaces --set-gtid-purged=OFF hrs_ci > "$HRS_ARCHIVE_WORK/source.sql"
docker exec -e MYSQL_PWD=ci-only-root "$HRS_MYSQL_CONTAINER" mysql -uroot -N -B -e "SELECT TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME, GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='hrs_ci' ORDER BY TABLE_NAME, ORDINAL_POSITION" > "$HRS_ARCHIVE_WORK/source.columns"
docker exec -e MYSQL_PWD=ci-only-root "$HRS_MYSQL_CONTAINER" mysql -uroot -N -B -e "SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION, CREATE_OPTIONS, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA='hrs_ci' ORDER BY TABLE_NAME" > "$HRS_ARCHIVE_WORK/source.tables"
# Extra flags avoid tablespace privilege and global GTID side effects. Credentials
# remain those supplied by Spatie for the application account.
docker exec "$HRS_MYSQL_CONTAINER" mysqldump "${args[@]}" --no-tablespaces --set-gtid-purged=OFF
