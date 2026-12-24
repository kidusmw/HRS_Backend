#!/usr/bin/env bash
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${APP_ENV:-}" == testing && "${DB_CONNECTION:-}" == sqlite && "${DB_DATABASE:-}" == ':memory:' ]]
python3 tests/Support/mutation-controls.py
