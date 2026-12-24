# Pest stabilization — initial test audit

Baseline: `956bef751c6c697a23d44701b0b6945da0299680` (main). Candidate test commits: `ba57adac662f7d406f1da5fdb647d795f11f9021`, `6dc519840d7f0ffbc6de4b8f0d54c9d7055e83d1`.

Scope: existing Laravel functionality only; no production controller, service, migration, dependency or route changes. Factory changes are test fixture corrections; shared factory use by seeders should be checked. The recursive baseline tree was enumerated without truncation. All eight baseline test files plus Pest bootstrap and TestCase were inspected; production review was risk-based, not exhaustive.

## Existing test defects and corrections

- Registration fixtures lacked the required E.164 phone; supply unique phones, fake notifications, assert role, hashed password, verification state, duplicate phone and validation failure/no writes.
- Staff creation fixtures lacked hotel and supervisor; correct fixtures and check same-hotel manager, persisted role, password, rejected cross-hotel read/write/delete and invalid supervisor. Replace repeated route denial with dataset. Verify stored token abilities and actual token deletion on role and active changes instead of testing cached actingAs identity.
- Hotel factory referred to removed address field. Supply city/country instead; update API create and resource assertions. Do not change production schema.
- Superadmin user creation tests used roles rejected by StoreUserRequest and omitted required phone_number. Align success fixtures with existing accepted admin role; preserve password-required test. Password reset response no longer returns a password; assert notification content corresponds to stored hash and response omits password.
- Dashboard test asserted totalBookings >= 0 despite creating three bookings; assert exact count.
- Replace tautological unit test with persisted role identifiers; convert homepage smoke to Pest; remove unused scaffold helpers.
- Login role loop becomes a dataset; validate issued token owner, hidden password, wrong credentials, and token rotation.
- Add customer availability cases for overlap, maintenance, tenant isolation and missing/reversed dates. Add unsigned and bad-signature webhook denial with gateway mocked and no verification call.

## Verification and gaps

Runtime not executed: this environment has a PHP executable but no Composer or repository checkout; git network access failed. No claim of green tests, migration success, coverage percentage or CI result. Candidate requires independent review and execution in a disposable environment.

Run: composer install; configure a test-only APP_KEY and isolated database; php artisan config:clear; vendor/bin/pest. Run vendor/bin/pint --test on touched files, then repeat against disposable MySQL with explicit test-only DB settings overriding phpunit.xml SQLite defaults. Do not run migrations against production. Use HTTP/notification fakes and never call real Chapa endpoints. No MySQL concurrency evidence from SQLite.

Remaining: audit all controllers/migrations and tests around booking transitions, payment callbacks/replays/refunds, walk-in failure recovery, cancellation, date boundaries, pricing, account state enforcement, password reset, OAuth, tenant access by role, backups and reporting. Add reproducing regression tests for each confirmed defect in the fix commit; do not assert defective behavior as desired behavior. Preserve public API contracts except deliberate bug corrections.

See [FIX-BACKLOG.md](FIX-BACKLOG.md).


## Superseding execution status

The preceding sections preserve the initial audit state, not the current candidate state. Run 51613062622 (tested commit 4eb9c775cfc28055f854bf49eabc5cffb17445d8): https://github.com/kidusmw/HRS_Backend/actions/runs/51613062622. SQLite and MySQL baseline 233 passed / 1230 assertions each. Ordinary regressions 20 failed / 53 assertions each. MySQL concurrency 4 failed / 52 assertions. 257 unique cases; 24 reproduced scenarios, not distinct bugs. 2618 primary suite assertions (excluding repeat coverage and mutation). Coverage SQLite baseline: 4139/5282 lines (78.36%), 1099/1758 branches (62.51%), 180/342 methods (52.63%), 54/122 classes (44.26%), 362/21416 paths (1.69%). Six selected mutants killed. Runtime API 112/112 method/URI pairs, no differences after HEAD exclusion. Both restore gates passed. Artifact https://github.com/kidusmw/HRS_Backend/actions/runs/51613062622/artifacts/17777764803 (limited retention).

The complete candidate does contain two narrow production-affecting corrections: SQLite LENGTH vs MySQL CHAR_LENGTH in users phone migration; receptionist reporting date predicates changed to whereDate for both boundaries. Two factories corrected. No payment/security/inventory bug fixes. Full diff and original contract review required. Local dependency limitation was overcome using GitHub Actions. Pint not verified. See final handoff.
