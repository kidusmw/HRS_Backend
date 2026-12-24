# Pest expansion — coverage and execution inventory

Baseline for this expansion: b8821f27bf5f483461e8eba60618fd274ef88169. Test changes are candidates from static source inspection, not verified green results. No controllers/services/migrations/dependencies changed. ReservationFactory fixes an invalid random interval (checkout could be before the generated check-in or Faker could throw), including when overrides are supplied.

| Existing surface | Candidate coverage | Remaining gaps |
|---|---|---|
| Auth register/login/profile | Validation, role, stored tokens, password change | Verify email/password reset, logout real bearer, state policy across routes |
| Google callback | Mocked new identity and missing email | State/correlation, verified claims, existing privileged account linking (T06) |
| Admin staff/rooms | Role, hotel isolation, supervisor, room create/validation/list/delete guard | Update rules, room status lifecycle, admin image/log/payment/settings isolation |
| Receptionist reservations | Walk-in cash/transfer, validation, overlap, foreign hotel, transition denial, full lifecycle | Boundary policy, guest-account collision, check-in late, concurrency |
| Customer reservations and availability | Ownership, price/nights, invalid dates, maintenance, no foreign rooms | Calendar endpoints, guest counts, quote agreement, expired intent and initiation recovery |
| Chapa | Mock success/failure, sequential replay, mismatches, owner polling, refund eligibility and provider failure; fake HTTP payload/error/connection failure | Concurrent webhook/refund, ambiguous provider outcomes, callback/intent verification, terminal states and provider refund semantics |
| Reporting | Existing dashboard metrics | Month boundaries, historical rates, hotel-scoped manager/receptionist reports |
| Backups | Superadmin route authorization only | Creation, artifact isolation, download, restore verification in disposable environment |
| Database | Existing SQLite feature tests; failure injection regression | MySQL independent connections, migrations, constraint parity, deadlocks, data retention |
| Other existing routes | Not systematically tested | Manager attendance/overrides/alerts, notifications, reviews, hotel search and image operations, settings, logs |

## Run commands (isolated checkout)

- composer install
- Ensure a test-only APP_KEY; clear config cache; verify database is disposable and not production.
- vendor/bin/pest (configured Unit and Feature suites)
- vendor/bin/pest tests/Regression (explicit path; currently expected to expose known defects, not a green-suite claim)
- vendor/bin/pint --test tests database/factories
- Repeat normal and regression suites on isolated MySQL using test-specific DB_CONNECTION, DB_DATABASE, DB_HOST and credentials, not a production .env. Verify effective configuration before migrating.

Regression directory intentionally outside phpunit.xml default Feature/Unit directories. Promote each regression into Feature after corresponding fix and verification, and remove the duplicate from Regression. Never mark as passing via skip or assertions of broken behavior.

Executable regression candidates: B01 refund ownership; B03 alternate room; B06 pending payment intent; B04 payment retention; B09 walk-in local persistence failure. B03's existing unordered candidate selection is engine-dependent; the test is an invariant, not proof of deterministic failure. B09 tests atomicity, not concurrency.

Concurrency remains a distinct gate: require independent committed connections/processes and deterministic synchronization for two online requests, online vs walk-in, duplicate webhook, duplicate refund; assert persisted financial and inventory invariants. SQLite, a single RefreshDatabase transaction, sequential requests, and mocked locks cannot prove concurrency. Do not run against production or real payment provider. Do not add dependencies or CI workflows without review.

No Composer or vendor dependencies available here; no runtime results, measured coverage or mutation score. This is a domain coverage matrix, not exhaustive endpoint coverage. Continue reviewing remaining sources before declaring CP01 complete.

## Current follow-up

Run #5 at b6c0566: MySQL 138 passed; SQLite 137 passed and one reporting failure; 10 named regressions failed on both; four MySQL concurrency cases reproduced again. Date-aware reporting correction, logical database restore rehearsal and one targeted mutation smoke are added at c38d61b, pending CI verification. See [additional gates](RESTORE-AND-MUTATION-GATES.md) and [route inventory](API-ROUTE-INVENTORY.md). 112 declared routes, 44 candidate mappings, 68 unmapped; not measured coverage. Independent review and actual full-backup artifact restoration remain open.
