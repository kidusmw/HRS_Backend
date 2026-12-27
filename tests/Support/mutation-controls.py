"""Small, explicit security/business mutation controls; not a full mutation score."""
import os
import re
import subprocess
from pathlib import Path

assert os.environ.get("GITHUB_ACTIONS") == "true"
assert os.environ.get("APP_ENV") == "testing"
assert os.environ.get("DB_CONNECTION") == "sqlite"
assert os.environ.get("DB_DATABASE") == ":memory:"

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

killed = 0
for name, filename, old, count, new, test, filter_text, expected in CASES:
    print(f"CONTROL: {name}", flush=True)
    path = Path(filename)
    original = path.read_bytes()
    source = original.decode()
    assert source.count(old) == count, f"Unexpected source shape: {name}"
    baseline = run(test, filter_text)
    assert baseline.returncode == 0 and re.search(r"Tests:\s+\d+ passed", baseline.stdout), f"Invalid baseline: {name}"
    try:
        path.write_text(source.replace(old, new, 1))
        subprocess.run(["php", "-l", filename], check=True)
        mutant = run(test, filter_text)
        assert mutant.returncode == 1, f"Survived or errored: {name}"
        assert re.search(r"Tests:\s+\d+ failed", mutant.stdout), f"No test failure: {name}"
        if name.startswith("M04"):
            assert re.search(r"at tests/Feature/Auth/AccountRecoveryTest\.php:\d+", mutant.stdout)
            assert "PersonalAccessToken::findToken($oldToken)" in mutant.stdout
        assert re.search(expected, mutant.stdout, re.I), f"Unexpected failure oracle: {name}"
        killed += 1
        print(f"KILLED: {name}", flush=True)
    finally:
        path.write_bytes(original)
    assert path.read_bytes() == original

print(f"PASS: {killed}/{len(CASES)} selected mutants killed. Not a repository-wide mutation score.")
