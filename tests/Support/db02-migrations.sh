#!/usr/bin/env bash
# Qualification only; never target an external database.
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "$DB_CONNECTION" == pgsql && "$DB_HOST" == 127.0.0.1 && "$DB_PORT" == 5432 && "$DB_DATABASE" == hrs_db02_ci && "$DB_USERNAME" == hrs_db02_ci && -z "${DB_URL:-}" && -n "${DB02_CONTAINER:-}" ]]
case "$DB02_FIXTURE" in fresh|valid|duplicate|null|empty) ;; *) exit 2;; esac
mkdir -p build/db02
exec > >(tee build/db02/transcript.txt) 2>&1
echo "DB02 fixture=$DB02_FIXTURE commit=$(git rev-parse HEAD)"
php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); $c = config("database.connections.pgsql"); if (config("database.default") !== "pgsql" || $c["host"] !== "127.0.0.1" || (string) $c["port"] !== "5432" || $c["database"] !== "hrs_db02_ci" || $c["username"] !== "hrs_db02_ci" || !empty($c["url"])) { exit(1); } $row = Illuminate\Support\Facades\DB::selectOne("SELECT current_database() AS db, current_user AS usr, version() AS version"); if ($row->db !== "hrs_db02_ci" || $row->usr !== "hrs_db02_ci") { exit(1); } echo json_encode($row), PHP_EOL;'
sql() { docker exec -i "$DB02_CONTAINER" psql -X -v ON_ERROR_STOP=1 -U hrs_db02_ci -d hrs_db02_ci "$@"; }
scalar() { sql -Atqc "$1"; }
[[ "$(scalar "SELECT count(*) FROM information_schema.tables WHERE table_schema='public'")" == 0 ]]
target=2025_12_28_000002_make_hotels_phone_unique_and_required
if [[ "$DB02_FIXTURE" != fresh ]]; then
  args=()
  for f in database/migrations/*.php; do
    [[ "$(basename "$f" .php)" < "$target" ]] || break
    args+=("--path=$f")
  done
  [[ "${#args[@]}" -gt 0 ]]
  php artisan migrate --force "${args[@]}" --no-interaction
  [[ "$(scalar "SELECT count(*) FROM migrations WHERE migration='$target'")" == 0 ]]
  phone2="'251700000002'"
  case "$DB02_FIXTURE" in duplicate) phone2="'251700000001'";; null) phone2=NULL;; empty) phone2="''";; esac
  sql -c "INSERT INTO hotels(name,city,country,phone) VALUES ('DB02 A','Fixture','ET','251700000001'), ('DB02 B','Fixture','ET',$phone2)"
  sql -Atqc "SELECT id,name,city,country,phone FROM hotels ORDER BY id" > build/db02/before.tsv
fi
set +e
php artisan migrate --force --no-interaction > build/db02/migrate.log 2>&1
rc=$?
set -e
cat build/db02/migrate.log
echo "MIGRATION_EXIT=$rc"
case "$DB02_FIXTURE" in
  duplicate|null|empty)
    [[ "$rc" -ne 0 ]]
    # Symfony Console wraps diagnostics across lines; normalize whitespace, not meaning.
    python3 - "$DB02_FIXTURE" <<'PY'
import sys
from pathlib import Path
text = ' '.join(Path('build/db02/migrate.log').read_text().split())
expected = ('Cannot enforce hotels.phone UNIQUE: found duplicate phone values.'
            if sys.argv[1] == 'duplicate' else
            'Cannot enforce hotels.phone NOT NULL + UNIQUE: found hotels with NULL/empty phone.')
assert expected in text, expected
PY
    [[ "$(scalar "SELECT count(*) FROM migrations WHERE migration='$target'")" == 0 ]]
    [[ "$(scalar "SELECT is_nullable FROM information_schema.columns WHERE table_schema='public' AND table_name='hotels' AND column_name='phone'")" == YES ]]
    [[ "$(scalar "SELECT count(*) FROM pg_indexes WHERE schemaname='public' AND indexname='hotels_phone_unique'")" == 0 ]]
    sql -Atqc "SELECT id,name,city,country,phone FROM hotels ORDER BY id" > build/db02/after.tsv
    diff -u build/db02/before.tsv build/db02/after.tsv
    echo "PASS: rejected invalid historical phone without mutating fixture or applying target migration"
    ;;
  fresh|valid)
    [[ "$rc" -eq 0 ]]
    expected=$(find database/migrations -maxdepth 1 -name '*.php' | wc -l | tr -d ' ')
    [[ "$(scalar "SELECT count(*) FROM migrations")" == "$expected" ]]
    if [[ "$DB02_FIXTURE" == valid ]]; then
      sql -Atqc "SELECT id,name,city,country,phone FROM hotels ORDER BY id" > build/db02/after.tsv
      diff -u build/db02/before.tsv build/db02/after.tsv
    fi
    [[ "$(scalar "SELECT is_nullable FROM information_schema.columns WHERE table_schema='public' AND table_name='hotels' AND column_name='phone'")" == NO ]]
    [[ "$(scalar "SELECT is_nullable||':'||character_maximum_length FROM information_schema.columns WHERE table_schema='public' AND table_name='users' AND column_name='phone_number'")" == YES:20 ]]
    [[ "$(scalar "SELECT count(*) FROM pg_indexes WHERE schemaname='public' AND indexname IN ('hotels_phone_unique','users_phone_number_unique') AND indexdef LIKE 'CREATE UNIQUE INDEX%'")" == 2 ]]
    sql -c "SELECT table_name,column_name,data_type,is_nullable,character_maximum_length,numeric_precision,numeric_scale FROM information_schema.columns WHERE table_schema='public' ORDER BY table_name,ordinal_position" > build/db02/columns.txt
    sql -c "SELECT tablename,indexname,indexdef FROM pg_indexes WHERE schemaname='public' ORDER BY tablename,indexname" > build/db02/indexes.txt
    sql -c "SELECT conrelid::regclass,conname,pg_get_constraintdef(oid) FROM pg_constraint WHERE connamespace='public'::regnamespace ORDER BY conrelid::regclass::text,conname" > build/db02/constraints.txt
    sql <<'SQL'
BEGIN;
INSERT INTO hotels(name,city,country,phone) VALUES ('DB02 Probe','Fixture','ET','251700000099');
DO $probe$
BEGIN
  BEGIN
    INSERT INTO hotels(name,city,country,phone) VALUES ('Duplicate Probe','Fixture','ET','251700000099');
    RAISE EXCEPTION 'unique constraint not enforced';
  EXCEPTION WHEN unique_violation THEN
    IF SQLSTATE <> '23505' THEN RAISE; END IF;
    RAISE NOTICE 'PASS: hotel phone duplicate SQLSTATE 23505';
  END;
  BEGIN
    INSERT INTO hotels(name,city,country,phone) VALUES ('Null Probe','Fixture','ET',NULL);
    RAISE EXCEPTION 'not null constraint not enforced';
  EXCEPTION WHEN not_null_violation THEN
    IF SQLSTATE <> '23502' THEN RAISE; END IF;
    RAISE NOTICE 'PASS: hotel phone null SQLSTATE 23502';
  END;
END
$probe$;
ROLLBACK;
SQL
    # Catalog identity excluding data, OIDs, sequence current values and migration batches.
    sql -Atqc "SELECT jsonb_build_array(table_name,ordinal_position,column_name,data_type,udt_name,is_nullable,column_default,character_maximum_length,numeric_precision,numeric_scale,datetime_precision,is_identity,is_generated,generation_expression)::text FROM information_schema.columns WHERE table_schema='public' ORDER BY table_name,ordinal_position" > build/db02/catalog-columns.jsonl
    sql -Atqc "SELECT jsonb_build_array(tablename,indexname,indexdef)::text FROM pg_indexes WHERE schemaname='public' ORDER BY tablename,indexname" > build/db02/catalog-indexes.jsonl
    sql -Atqc "SELECT jsonb_build_array(conrelid::regclass::text,conname,contype,condeferrable,condeferred,convalidated,pg_get_constraintdef(oid))::text FROM pg_constraint WHERE connamespace='public'::regnamespace ORDER BY conrelid::regclass::text,conname" > build/db02/catalog-constraints.jsonl
    sql < tests/Support/db02-physical.sql
    sql < tests/Support/db02-query-types.sql
    echo "PASS: all $expected migrations and physical phone checks"
    ;;
esac
