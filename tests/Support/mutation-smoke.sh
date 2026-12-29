#!/usr/bin/env bash
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${APP_ENV:-}" == testing && "${DB_CONNECTION:-}" == pgsql && "${DB_DATABASE:-}" == hrs_db02_ci && "${DB_HOST:-}" == 127.0.0.1 && "${DB_PORT:-}" == 5432 && "${DB_USERNAME:-}" == hrs_db02_ci && -z "${DB_URL:-}" ]]
python3 tests/Support/mutation-controls.py
