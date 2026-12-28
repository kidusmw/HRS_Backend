# CP08 — Final stabilization verification

## Baseline and boundaries

CP08 is the final existing Laravel/PHP stabilization checkpoint, not a release or new-feature authorization. Owner authorized CP08 work while CP06–CP07 are independently unapproved. Start from frozen CP07 `a3886f3081616a0c90f71821758cc4dc12e80f81`, branch stabilization/cp08-final-verification; PR #68 stays frozen and review-ready; CP06 #66 preserved as history. No merges or deployment. Final combined CP06/07 exact push 52329254476 and actual PR 52329328031 at merge 2577889d0c0b31a16a949cc1fd224d7a93d0fc98 have identical tree 7193fe244e9bac66800ecaef325ee50a571ad015, each 694 permanent tests/4174 assertions, cache 6/30, 17 failed/4 passed/70 regression assertions, all 17 full inherited records unchanged excluding duration, 6 selected mutants, 113 routes, 192 Pint clean, five complete manifests at execution SHA. Overall workflow red only for known regressions.

## Execution gates

- A: finish risk-based remaining source review, record concrete remaining findings and inspected paths (not merely enumerate files); no cosmetic expansion.
- B: disposition of the 42 overlapping audit-register entries and independent review residuals; keep frozen 17 regression records (16 provider FI-01/FI-02 cases, one B03 allocation execution error). Distinguish qualified, held, deferred and unresolved. For newly established material defects, RED before smallest correction; preserve prior tests.
- C: exact-head SQLite baseline/regressions, cache, route inventory, mutation, changed-file Pint and all manifests. Optional isolated PCOV run is measurement, not coverage threshold. Review historical restore/backup evidence and current support boundaries without claiming PostgreSQL qualification; DB-00 owns PostgreSQL migrations, locking, recovery and Neon. MySQL opt-in evidence is historical/engine-specific, not a substitute. No real Chapa calls, R2 provisioning, frontend compatibility work, deployment or Rust.
- D: final readiness report, limitations, independent review and explicit owner merge authorization. Stabilization completion is not production readiness.

## A initial source review

Inventory at base (not truncated): 142 app files, 14 config files, 38 migrations, 4 seeders. Reviewed actual source of all four seeders, Hotel model fillable, bootstrap/app.php, routes/web.php and console.php, Backup/Hotel/User/Settings policies, AppServiceProvider, CORS/Sanctum/session/backup/filesystems configs (selected operational settings), and current pest-stabilization workflow gate definitions. Prior phase-specific source reviews remain valid unless superseded; remaining controllers/services/requests/resources/migration paths still need risk-based reconciliation.

### CP08-F01 — unsafe demo seeding (material release blocker)

DatabaseSeeder invokes SuperAdminSeeder and SampleDataSeeder. Both can create active verified privileged users using fixed demo passwords without an environment guard; SuperAdminSeeder prints a plaintext demo credential. Source-confirmed unsafe operational path, not evidence that any live account exists or has been compromised. Require explicit local/testing allowlist for demo seed entrypoints, no credential output, no writes in production/staging before any fixture processing. Direct invocation must not bypass guard. RED controls exercise production/staging only against isolated test DB, not a live system. Preserve local/testing demo intent and real registration/auth semantics. Do not seed any external environment. Existing deployed accounts, if any, need separate owner-authorized inventory/rotation, not automatic deletion.

### CP08-F02 — stale sample data (source finding; separate verification)

SampleDataSeeder supplies legacy address keys while Hotel fillable now has city/country and not address. Check actual current schema/seed behavior in isolated tests before deciding minimal local demo correction. Do not conflate fixture failure with protection against unsafe seeding.

### Operational boundaries

CORS uses existing explicit Render/local origins and credentials; new frontend host configuration belongs to combined rollout, not this backend-only checkpoint. Session cookie security and production debug/environment settings require deployment checks. Backup config contains placeholder monitoring/notification destinations and optional archive password; current operational restore and remote-storage qualification must be explicit, not inferred from SQLite application tests. Policies reviewed at source level; no new policy correctness claim without route/action and test reconciliation. No production deployment or credential access performed.

## A RED candidate

Six environment/entrypoint controls in tests/Regression/CP08DemoSeederSafetyTest.php, requiring explicit exception and unchanged user/hotel rows in isolated DB for all three demo seed entrypoints in production and staging. They are intended to fail before guard implementation; actual RED evidence required. No application, schema, provider, frontend, workflow, CP06/CP07 or main/develop changes. Remaining source review and F02 reproduction pending.
