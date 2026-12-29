#!/usr/bin/env bash
# Disposable GitHub Actions PostgreSQL + local PgBouncer only.
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${APP_ENV:-}" == testing && "${DB_CONNECTION:-}" == pgsql && "${DB_HOST:-}" == 127.0.0.1 && "${DB_PORT:-}" == 5432 && "${DB_DATABASE:-}" == hrs_db02_ci && "${DB_USERNAME:-}" == hrs_db02_ci && "${DB_PASSWORD:-}" == ci-only-disposable && -z "${DB_URL:-}" && -n "${DB02_CONTAINER:-}" ]]
mkdir -p build/db02-connections
exec > >(tee build/db02-connections/transcript.txt) 2>&1
echo "DB02-E commit=$(git rev-parse HEAD)"
scratch=$(mktemp -d)
pool_pid=
cleanup() {
  if [[ -n "$pool_pid" ]]; then kill "$pool_pid" 2>/dev/null || true; fi
  rm -rf "$scratch"
}
trap cleanup EXIT
sql() { docker exec -i "$DB02_CONTAINER" psql -X -v ON_ERROR_STOP=1 -U hrs_db02_ci -d hrs_db02_ci "$@"; }
[[ "$(sql -Atqc "SELECT count(*) FROM information_schema.tables WHERE table_schema='public'")" == 0 ]]
# Generate a disposable self-signed certificate (encryption test, not CA/hostname verification).
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=localhost' -addext 'subjectAltName=IP:127.0.0.1,DNS:localhost' -keyout "$scratch/server.key" -out "$scratch/server.crt" 2>/dev/null
chmod 600 "$scratch/server.key"
docker cp "$scratch/server.key" "$DB02_CONTAINER:/tmp/db02-server.key"
docker cp "$scratch/server.crt" "$DB02_CONTAINER:/tmp/db02-server.crt"
docker exec -u root "$DB02_CONTAINER" sh -c 'chown postgres:postgres /tmp/db02-server.key /tmp/db02-server.crt && chmod 600 /tmp/db02-server.key'
sql -c "ALTER SYSTEM SET ssl_cert_file = '/tmp/db02-server.crt'"
sql -c "ALTER SYSTEM SET ssl_key_file = '/tmp/db02-server.key'"
sql -c "ALTER SYSTEM SET ssl = 'on'"
sql -c 'SELECT pg_reload_conf()'
for i in {1..20}; do
  [[ "$(sql -Atqc 'SHOW ssl')" == on ]] && break
  sleep 1
done
[[ "$(sql -Atqc 'SHOW ssl')" == on ]]
php artisan config:clear
DB_SSLMODE=require php artisan migrate --force --no-interaction
# A rendered Laravel console exception can exit zero. Require each success marker too.
run_connection_probe() {
  local mode=$1 marker="PASS $1:"
  if [[ "$mode" == pool-no-tls ]]; then marker='PASS E04: pool refuses non-TLS client'; fi
  php tests/Support/db02-connection-probe.php "$mode" | tee "$scratch/$mode.log"
  grep -Fq "$marker" "$scratch/$mode.log" || { echo "FAIL: missing $mode completion"; return 1; }
}
DB_SSLMODE=require run_connection_probe direct-fields
# Deliberately vary the base port and sslmode; the URL must override both.
DB_PORT=1 DB_SSLMODE=disable DB_URL='postgresql://hrs_db02_ci:ci-only-disposable@127.0.0.1:5432/hrs_db02_ci?sslmode=require' run_connection_probe direct-url
# Package installed only on disposable runner; process listens on loopback.
pgbouncer --version
printf '"hrs_db02_ci" "ci-only-disposable"\n' > "$scratch/users.txt"
chmod 600 "$scratch/users.txt"
cat > "$scratch/pgbouncer.ini" <<EOF
[databases]
hrs_db02_ci = host=127.0.0.1 port=5432 dbname=hrs_db02_ci
[pgbouncer]
listen_addr = 127.0.0.1
listen_port = 16432
unix_socket_dir = $scratch
auth_type = plain
auth_file = $scratch/users.txt
pool_mode = transaction
default_pool_size = 1
max_client_conn = 10
max_prepared_statements = 100
client_tls_sslmode = require
client_tls_key_file = $scratch/server.key
client_tls_cert_file = $scratch/server.crt
server_tls_sslmode = require
EOF
pgbouncer "$scratch/pgbouncer.ini" > build/db02-connections/pgbouncer.log 2>&1 &
pool_pid=$!
for i in {1..20}; do
  kill -0 "$pool_pid"
  if (echo > /dev/tcp/127.0.0.1/16432) 2>/dev/null; then break; fi
  sleep 1
done
export DB_PGSQL_TRANSACTION_POOL=true
DB_SSLMODE=disable DB_URL='postgresql://hrs_db02_ci:ci-only-disposable@127.0.0.1:16432/hrs_db02_ci?sslmode=require' run_connection_probe pool-url
DB_SSLMODE=require DB_URL='postgresql://hrs_db02_ci:ci-only-disposable@127.0.0.1:16432/hrs_db02_ci?sslmode=disable' run_connection_probe pool-no-tls
echo 'PASS E: local direct and transaction-pooled TLS qualification; Neon endpoint not exercised'
