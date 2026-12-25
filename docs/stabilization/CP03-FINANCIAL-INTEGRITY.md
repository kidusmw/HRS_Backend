# CP03 — Payment and financial integrity

Provisional base: 470ede3d61f5706cce4fba5428b175f43a525589 (CP02 327e22bfb60d57e7b9ed2cb200efa2da01310832 plus owner CI optimization). CP01/CP02 remain unmerged; CP02 PR #49 and evidence PR #53 are not modified. Reconcile any independently approved upstream changes and repeat validation before CP03 integration. No main merge, release or real provider calls.

## Scope and RED evidence

Superseding CP01 backlog assigns T02–T05, B06–B07, T19–T21 to CP03. B03/B09 and inventory/date/guest policy belong to CP04; destructive history retention to CP05; reporting to CP06. Financial interactions with these paths must be safe, but do not claim their later defects fixed. Preserve existing security and test controls.

Reference CI: https://github.com/kidusmw/HRS_Backend/actions/runs/51794772538
- Coverage: 340 passed / 1844 assertions, PCOV statements 4349/5357, methods 181/347. Both normal suites green; security concurrency, mutation, restore and archive green.
- Ordinary regression: 23 failures / 1 pass per engine; includes five T02 cases, B06 and three T03 outcome cases. Four MySQL concurrency failures include T03 duplicate refund, T05 duplicate webhook exception, and two B09 inventory races (one mixed T05).
- Pint: 33 issues across 97 files, inherited. Do not weaken or suppress red gates. Manual Xdebug evidence on candidate before freeze.

## Source investigation

- VerifyChapaPaymentAction directly overwrites payment status, resets paid_at, dereferences nullable reservation, and does not validate provider money/reference. HandleChapaWebhookAction separately mutates the same payment, skips already paid rows even when no reservation is linked, validates against intent with float tolerance, and may save stale mismatch/failure outside locking. Its allocation failure rolls back verified capture. B06 pending incorrectly fails the intent.
- RefundChapaPaymentAction checks status/window before transaction, ignores provider result, calls network inside transaction and marks all related states refunded/failed. Controller checks ownership before action, not under action locks. ChapaClient refund endpoint is a placeholder and missing status defaults to refunded.
- InitiatePaymentForIntentAction writes a payment inside an uncommitted transaction before network I/O, ignores expiry, and does not reconcile DTO money with intent. ReservationIntentController creates a new intent and random reference on each request; define replay semantics without conflating independent bookings. Legacy InitiateChapaPaymentAction calls provider before local payment creation; confirm reachability before deciding disposition.
- Reservation::calculatePaymentStatus sums across currencies, uses float arithmetic and overwrites refunded-only status with pending. Existing intent creation quotes ETB and sets expiry at 24 hours. Payment amount is decimal(10,2); original transaction reference index is not unique; inspect subsequent migrations and existing records before proposing constraints.

## Provider contract (public documentation checked 2026-12-25)

https://developer.chapa.co/integrations/accept-payments
https://developer.chapa.co/integrations/verify-payments
https://developer.chapa.co/integrations/webhooks
https://developer.chapa.co/refund

Initialize POST /transaction/initialize, verify GET /transaction/verify/{merchant_tx_ref}. Chapa documents verification of status, amount, currency, tx_ref and mode before fulfillment. Refund POST /refund/{provider_payment_reference}, optional unique merchant refund reference, reason and explicit amount; refund verification GET /refund/{refund_ref_id}/verify. Refund data statuses initiated/processing/refunded/reversed; only confirmed refunded is terminal success. Retain both merchant and provider reference; do not assume they are interchangeable. A unique reference is not evidence of safe retry/idempotency semantics or a lookup endpoint by merchant refund reference. If provider accepted but no refund ref_id was received, preserve uncertainty and block a blind retry; require evidence-based reconciliation. No real gateway traffic.

## Bounded remediation sequence (proposed)

1. T02/B06/T20/T05: one validated settlement transition shared by verification and webhook; lock/reload current payment and intent, preserve captured/refunded state and first paid_at; integer minor-unit money equality, expected currency and provider identity, explicit unknown/mismatch handling. Test both delivery orders, stale pending/failure and independent MySQL same-reference race. Existing linked reservation and HTTP positives retained.
2. B07/T05: durable capture separate from fulfillment; same-reference retry only fulfills once, never requires another charge; failure retains correlation and evidence. Do not change allocation policy or claim mixed inventory races solved. Test no inventory, injected local failure, replay and eventual recovery.
3. T04/T19: commit durable checkout correlation before network, check expiry at boundary and amount/currency against locked intent; explicit ambiguous outcomes and safe retry policy. Evaluate HTTP retries creating new intents and legacy action. No inferred provider guarantees.
4. T03: durable refund claim before network, revalidate actor ownership, status and eligibility under lock, one external attempt for unresolved operation; verify provider outcome and persist reference, money and status; recover known reference without duplicate POST. Test accepted/processing/reversed/refunded/malformed/timeouts, local failure, races and owner HTTP control. Preserve current 24-hour policy unless explicit change approved.
5. T21: reconcile qualifying amounts in same currency using minor units, define partial/refunded aggregate consistently with existing contract and test actual writes. Do not redefine revenue reporting.
6. Promote fixed regressions without deleting original coverage; both database baseline suites, focused regression tests, real independent-process MySQL financial races, six mutation controls, restore/archive, scoped formatting, manual Xdebug and independent review. Record inherited failures and exact tested SHA.

No unapproved dependencies or schema changes; if durable uniqueness or recovery cannot be established using current schema, present the smallest justified migration and its existing-data/rollback implications before implementation. No new user-visible features, payment methods, or architecture rewrite. This plan is author-side, not independent approval.

## CP03-B.1 public verification evidence

RED 6a9f88b4a5e4233a1e745f7a22595cd63b5625cd, run 51799474242: all four added scenarios reproduced on both engines (27 failed, one passed, 76 assertions per ordinary regression suite).

GREEN b9300275073645f2fdc37dffa8e5fe253e7896b0, run https://github.com/kidusmw/HRS_Backend/actions/runs/51801454284: all nine public verification regressions passed on both engines, ordinary regression 18 failed / 10 passed / 101 assertions; baseline 340 passed / 1844 assertions on each engine. Coverage, mutation, security concurrency, restore and archive passed. Four inventory/payment races and 33 inherited style issues remain. Provider fixtures supplied the documented tx_ref without deleting assertions. Three passing regression files moved byte-for-byte into Feature/Payments to guard normal CI. Promotion execution pending.

The first correction is bounded to public verification: lock and reload, reject ambiguous/non-Chapa reference and successful money/reference mismatch, preserve paid/refunded status and first paid_at, handle nullable reservation, temporarily preserve intent-only success evidence without marking completed. Shared settlement, mode validation and capture recovery remain open. Public verification can still return a provider observation different from local status; resolve during shared transition. Later migration 2025_12_26_185101_update_payments_for_intents.php declares unique transaction_reference; actual deployed schema not verified. No migrations or external provider traffic.

Next RED evidence: signed HTTP webhook with mismatched returned reference, amount short by one minor unit, stored payment/intent money disagreement, and a stale failure arriving after a competing captured state. A positive signed HTTP control exercises pending then successful provider observation. Existing B06 and T05 RED evidence remains intact. A simulated competing update is not an independent-process concurrency proof; preserve existing T05 MySQL race and expand cross-path race evidence before closure.

## CP03-B.2 webhook settlement evidence

RED 91d7fffe326d4bef156d359fdb92ea11a6175e97 run 51804409798: eight intended failures on both databases, 26 failed / 1 passed / 76 assertions; promoted B.1 baseline 349 / 1893 assertions per engine. GREEN dd5ccd6aaf0fe9bcdd009b7b9bbeace043cd1ec7 run https://github.com/kidusmw/HRS_Backend/actions/runs/51805013572: all eight new and original B06 scenarios pass; 17 failed / 10 passed / 130 assertions per engine; baseline 349 / 1893 unchanged. MySQL same-reference duplicate webhook race passed with both independent sessions reaching the rendezvous and both reporting success, one payment and one reservation. Three remaining races (two B09-related, one T03); mutation, security concurrency, restore, archive and coverage passed. Pint 35 issues vs 33 inherited. Promote eight-case file without edits and split B06 test body into Feature; B03 cases preserved. Scope formatting to the two actions, verify next CI (not a claim that Pint passes).

## CP03-C RED design

Capture is a distinct durable financial event, not proof of reservation fulfillment. A validated external success must survive unavailable inventory or an injected reservation insert failure; a subsequent signed replay can resume fulfillment from stored evidence without another provider call. Public verification must not leave a confirmed external capture represented as initiated; a subsequent webhook should fulfill once even if the provider is unavailable. Distinct successful payments for the same confirmed intent must retain separate capture records, without creating another reservation or silently adding a second full charge to the existing reservation's balance. Proposed bounded handling: record the additional capture unlinked and expose it as requiring reconciliation; no automatic refund. Keep first capture timestamp, original metadata, provider correlation, and existing quote. A paid unfulfilled record is not a new booking status; existing paid status plus null reservation linkage and retained verified evidence distinguish it, with explicit reconciliation metadata proposed. No new allocation policy, schema change or provider retry assumption. Tests are synthetic; RefreshDatabase tests establish failure/replay state, not independent physical commits or cross-process guarantees. Cross-path MySQL races and refund-vs-fulfillment protocol remain required.
