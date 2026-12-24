#!/usr/bin/env bash
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${APP_ENV:-}" == testing && "${DB_CONNECTION:-}" == sqlite && "${DB_DATABASE:-}" == ':memory:' ]]
target=app/Http/Controllers/Api/Admin/PaymentController.php
work="$(mktemp -d)"
cp "$target" "$work/original.php"
trap 'cp "$work/original.php" "$target"; rm -rf "$work"' EXIT
vendor/bin/pest tests/Feature/Admin/PaymentIsolationTest.php --colors=never --fail-on-warning --fail-on-risky --fail-on-deprecation
python3 - "$target" <<'PY'
import sys
from pathlib import Path
p = Path(sys.argv[1])
s = p.read_text()
old = "$q->where('hotel_id', $hotelId);"
assert s.count(old) == 2, "unexpected source shape"
p.write_text(s.replace(old, "$q->whereNotNull('hotel_id');", 1))
PY
php -l "$target"
set +e
vendor/bin/pest tests/Feature/Admin/PaymentIsolationTest.php --colors=never --fail-on-warning --fail-on-risky --fail-on-deprecation > "$work/mutant.log" 2>&1
status=$?
set -e
cat "$work/mutant.log"
[[ "$status" == 1 ]]
grep -E '1 failed' "$work/mutant.log"
grep -Ei 'Failed asserting|Expected response count|actual response count' "$work/mutant.log"
echo 'PASS: targeted tenant-isolation mutant killed. This is not a repository-wide mutation score.'
