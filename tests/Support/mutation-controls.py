"""Small, explicit security/business mutation controls; not a full mutation score."""
import os
import json
import time
import re
import subprocess
from pathlib import Path

assert os.environ.get("GITHUB_ACTIONS") == "true"
assert os.environ.get("APP_ENV") == "testing"
assert os.environ.get("DB_CONNECTION") == "pgsql"
assert os.environ.get("DB_DATABASE") == "hrs_db02_ci"
assert os.environ.get("DB_HOST") == "127.0.0.1"
assert os.environ.get("DB_PORT") == "5432"
assert os.environ.get("DB_USERNAME") == "hrs_db02_ci"
assert not os.environ.get("DB_URL")

# Exact source shape, number of matching fragments, replacement, focused suite.
CASES = [
    ("M01 payment tenant filter", "app/Http/Controllers/Api/Admin/PaymentController.php",
     "$q->where('hotel_id', $hotelId);", 2, "$q->whereNotNull('hotel_id');",
     "tests/Feature/Admin/PaymentIsolationTest.php", "scopes payment listing",
     r"actual size 2 matches expected size 1"),
    ("M02 review completed-stay guard", "app/Http/Requests/Customer/StoreCustomerReviewRequest.php",
     "->where('status', 'checked_out')", 1, "->whereIn('status', ['checked_out', 'confirmed'])",
     "tests/Feature/Customer/HotelReviewTest.php", "requires the reviewing customer",
     r"Expected response status code \[422\] but received 201"),
    ("M03 email signature guard", "app/Http/Controllers/Api/Auth/VerifyEmailController.php",
     "if (! URL::hasValidSignature($request)) {", 1, "if (false) {",
     "tests/Feature/Auth/AccountRecoveryTest.php", "rejects invalid verification links",
     r"Expected response status code \[403\] but received 200"),
    ("M04 reset token revocation", "app/Http/Controllers/Api/Auth/PasswordResetController.php",
     "$user->tokens()->delete();", 1, "/* mutant: keep prior tokens */",
     "tests/Feature/Auth/AccountRecoveryTest.php", "resets a password once",
     r"Failed asserting that Laravel\\Sanctum\\PersonalAccessToken Object"),
    ("M05 occupied-room guard", "app/Http/Controllers/Api/Receptionist/RoomController.php",
     "if ($newStatus === 'occupied' && ! $hasCheckedInGuest) {", 1, "if (false) {",
     "tests/Feature/Receptionist/RoomOperationsTest.php", "rejects invalid status and occupied status",
     r"Expected response status code \[422\] but received 200"),
    ("M06 room overlap guard", "app/Http/Controllers/Api/Receptionist/RoomController.php",
     "->whereDate('check_in', '<=', $endDate)", 1, "->whereDate('check_in', '>', $endDate)",
     "tests/Feature/Receptionist/RoomOperationsTest.php", "lists only local rooms and excludes overlapping",
     r"actual size 1 matches expected size 0"),
]

def run(test, filter_text):
    command = ["vendor/bin/pest", test, "--filter", filter_text, "--colors=never",
               "--fail-on-warning", "--fail-on-risky", "--fail-on-deprecation",
               "--display-warnings", "--display-deprecations"]
    result = subprocess.run(command, text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=120)
    print(result.stdout, flush=True)
    return result

# Preserve the fail-fast behavior and all existing sensitivity oracles.
results = [{"control": case[0], "status": "not_executed"} for case in CASES]
killed = 0
try:
    for record, (name, filename, old, count, new, test, filter_text, expected) in zip(results, CASES):
        print(f"CONTROL: {name}", flush=True)
        started = time.monotonic()
        record["status"] = "error"
        try:
            path = Path(filename)
            original = path.read_bytes()
            source = original.decode()
            if source.count(old) != count:
                record["status"] = "invalid"
            assert source.count(old) == count, f"Unexpected source shape: {name}"
            baseline = run(test, filter_text)
            assert baseline.returncode == 0 and re.search(r"Tests:\s+\d+ passed", baseline.stdout), f"Invalid baseline: {name}"
            try:
                path.write_text(source.replace(old, new, 1))
                subprocess.run(["php", "-l", filename], check=True)
                mutant = run(test, filter_text)
                if mutant.returncode == 0:
                    record["status"] = "survived"
                assert mutant.returncode == 1, f"Survived or errored: {name}"
                assert re.search(r"Tests:\s+\d+ failed", mutant.stdout), f"No test failure: {name}"
                if name.startswith("M04"):
                    assert re.search(r"at tests/Feature/Auth/AccountRecoveryTest\.php:\d+", mutant.stdout)
                    assert "PersonalAccessToken::findToken($oldToken)" in mutant.stdout
                assert re.search(expected, mutant.stdout, re.I), f"Unexpected failure oracle: {name}"
            finally:
                path.write_bytes(original)
            assert path.read_bytes() == original
            record["status"] = "killed"
            killed += 1
            print(f"KILLED: {name}", flush=True)
        finally:
            record["seconds"] = round(time.monotonic() - started, 3)
finally:
    if report := os.environ.get("HRS_MUTATION_REPORT"):
        output = Path(report)
        output.parent.mkdir(parents=True, exist_ok=True)
        output.write_text(json.dumps({"controls": results}, indent=2) + "\n")

print(f"PASS: {killed}/{len(CASES)} selected mutants killed. Not a repository-wide mutation score.")
