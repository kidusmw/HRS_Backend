# MySQL concurrency regression gate

Candidate implementation: four independent-process Pest cases, outside default Unit/Feature suites. CI adds a fifth job (mysql, concurrency). It runs only with HRS_CONCURRENCY_TESTS=1, APP_ENV=testing, database hrs_ci on 127.0.0.1, no DB URL. Each case freshly migrates its disposable database; no production data or provider access. Never opt in on a database containing real data.

Two PHP processes bootstrap the actual Laravel application and establish distinct MySQL sessions. Fixtures are committed before workers start, without RefreshDatabase. Real bearer authentication is used for walk-in HTTP requests. Webhook and refund action paths use real ChapaClient with Laravel Http fakes and preventStrayRequests. A start barrier requires both sessions to exist. Targeted bounded rendezvous at availability read / verification / refund dispatch amplifies vulnerable interleavings without forcing a correct serialized implementation to deadlock. The three-second rendezvous is not a guarantee of overlap after a fix, and race-marker presence is diagnostic only. Each process has a 30-second deadline; infrastructure failures must not be accepted as valid regression failures.

| Case | Assertions | Scope limit |
|---|---|---|
| B09 walk-in vs walk-in | one reservation, one matching payment, one successful request | no policy change for adjacent dates |
| B09/T05 online vs walk-in | one room allocation, one linked payment, one fake verification | local inventory only, not external capture recovery |
| T05 duplicate webhook | one reservation and paid linked payment, both deliveries handled | no real provider or multi-host tests |
| T03 duplicate refund | one fake provider call, refunded payment and reservation | no assertion of real Chapa refund semantics or external idempotency |

Results pending runtime verification. A passing concurrency test cannot prove all schedules safe. Before closing these defects, require deterministic observed vulnerable schedules, repeated execution, independent review of locking/transaction protocol, failure injection, and reconciliation of externally successful but locally failed payments (B07/T02/T03/T04/T05). The known regression suites should remain red until actual bug corrections; never suppress them.

## Independent review assignment

Review exact candidate commit and diff from 97659e26e4b0d5137c19c5e235d36469f27f1067. Verify process and database isolation, safe destructive-test opt-in, start/race barrier semantics, real route authentication, fake request accounting, fixture determinism, cleanup, and adequacy of financial/inventory invariants. Check for false passes on rejected requests, worker exceptions, or missing barriers. Review CI logs for both baseline suites, five existing regression cases and four concurrency cases. Return findings with severity, file/line references and PASS/REQUEST_CHANGES. No production code changes, merge, or waiver of unresolved concurrency/recovery evidence. Reporting, backup/restore, OAuth security and remaining endpoint tests are still open. This is an assignment for a separate reviewer, not evidence of independent review.
