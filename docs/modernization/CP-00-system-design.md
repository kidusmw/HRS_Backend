# StayFinder 2.0 — CP-00: Domain analysis and target architecture

Status: Proposed; awaiting independent Codex review and owner approval.
Scope: HRS_Backend; no runtime changes in CP-00. Baseline: main, inspected 2026-12-19. Search index referenced 956bef751c6c697a23d44701b0b6945da0299680; branch contents should be checked against the actual base before implementation.

## 1. Goal and non-goals

Make a single-hotel staff/multi-hotel customer reservation platform correct under concurrent bookings, retries, provider outages, operational overrides, and tenant boundary violations. Preserve Laravel 12 modular monolith and existing user-facing functionality where safe. Do not introduce microservices, distributed locks, event sourcing, dynamic pricing, multi-room carts, or a new payment provider in this mission. Existing APIs remain compatible through adapters unless an unsafe behavior requires a documented contract change. Frontend changes require a separately reviewed compatibility plan.

## 2. Evidence and root causes

Paths relative to repository root. Static review, not runtime reproduction.

| Ref | Evidence | Root problem |
|---|---|---|
| A01 | app/Http/Controllers/Api/Admin/RoomController.php store/update; database/migrations/2025_11_02_000500_create_rooms_and_reservations.php | capacity means quantity on create but guest capacity in persistence; physical room identity absent |
| A02 | app/Http/Controllers/Api/Customer/AvailabilityController.php; app/Http/Controllers/Api/Receptionist/RoomController.php | current room status conflates serviceability, current occupancy and future availability; inclusive overlap blocks turnover |
| A03 | app/Actions/Payments/Chapa/CreateReservationIntentAction.php; HandleChapaWebhookAction.php; app/Http/Controllers/Api/Receptionist/ReservationController.php | no shared inventory claim before checkout; webhook selects first candidate only; walk-in has no atomic allocation/payment |
| A04 | app/Models/ReservationIntent.php; StoreReservationIntentRequest.php; HandleChapaWebhookAction.php | guests validated but dropped; amount quoted using one room and potentially assigned another; expiry not enforced |
| A05 | app/Actions/Payments/Chapa/VerifyChapaPaymentAction.php; HandleChapaWebhookAction.php | two writers for payment state; callback assumes reservation exists (null call rolls back transaction); webhook checks idempotency before lock; pending treated as failed; status regression risk |
| A06 | app/Actions/Payments/Chapa/InitiatePaymentForIntentAction.php; RefundChapaPaymentAction.php | network requests inside DB transactions; external success can survive local rollback; no visible durable recovery path |
| A07 | app/Http/Controllers/Api/Customer/Payments/ChapaPaymentController.php; RefundChapaPaymentAction.php | refund lacks ownership check; method/state and booking cancellation rules incomplete |
| A08 | app/Http/Controllers/Api/Manager/OverrideController.php; Receptionist/ReservationController.php; Receptionist/RoomController.php | status writes bypass invariants; non-atomic check-in/out; audit record separate |
| A09 | app/Http/Controllers/Api/Receptionist/ReservationController.php | email lookup mutates existing global user identity; auto-verifies unproven email for created guest; raw request logged |
| A10 | database/migrations/2025_11_02_000500_create_rooms_and_reservations.php; 2025_12_26_171056_create_payments_table.php; 2025_11_02_000200_create_audit_logs_table.php | cascading deletion can erase history/financial records/audit trail; verify final schema |
| A11 | routes/api.php; bootstrap/app.php; app/Http/Middleware/RoleMiddleware.php; app/Http/Controllers/Api/Auth/LoginController.php | role/account checks not uniform; token identity independently re-resolved; stateless OAuth without visible state binding; no explicit route throttles |
| A12 | app/Services/MetricService.php; Manager/OccupancyController.php; Manager/ReportController.php (search excerpts) | inconsistent sources for occupancy/revenue; investigate report definitions and backup consistency before CP-05 |
| A13 | 2025_12_26_185101_update_payments_for_intents.php | transaction_reference unique migration already exists; preserve/verify rather than add duplicate constraint |

## 3. Domain and invariants

Actors: customer owns online booking; walk-in guest is not necessarily an account; receptionist operates own hotel; manager performs constrained corrections; admin manages own hotel catalog/staff; superadmin has explicit global administration. One hotel per staff account retained until a concrete multi-hotel membership requirement. Role names are not substitutes for resource ownership. All privileged commands authenticate once, enforce active/verified account state, role and scope; anonymous public catalog is explicitly read-only. Guest snapshots are independent of account profile, never overwrite it from staff booking. Hotel scope is derived from trusted identity/resource, not submitted scope.

I01: Each physical room-night can have at most one active claim across all channels and maintenance blocks.
I02: Stay range is hotel-local date interval [check_in, check_out); check_out > check_in. Checkout day can be sold for a new stay, but physical check-in requires vacant and ready room; an overdue stay remains an operational conflict and blocks physical handover.
I03: A room is sellable for a date range only if all requested nights can be claimed, guest count fits, room/hotel is not retired, and applicable maintenance blocks are absent. Current occupancy alone never excludes future dates.
I04: Quote is immutable for its validity window, records room/type, guest count, currency, nightly price/total in integer minor units, dates and pricing version; no client-supplied price. Confirmed booking uses the held room and quote. Any reassignment preserves quoted amount/capacity and swaps inventory atomically.
I05: Every confirmed reservation has a durable inventory allocation and a valid payment/collection policy; all confirmed/check-in transitions are guarded. Reservation, payment and physical room state are distinct. No arbitrary status setter.
I06: Each provider transaction maps to at most one logical payment attempt; at most one accepted capture per booking; any extra captures are recorded and compensated, not ignored. A verified capture is never lost, even if no booking can be fulfilled. Provider success and local fulfillment are independent.
I07: Every command is authorized for actor, tenant and target; retries do not create a second business effect. State is reread under locks, not trusted from stale objects.
I08: Historical stays, payments/refunds and audit evidence survive room/hotel/account retirement. Anonymization and retention are explicit policies, not cascades.
I09: Money is tracked as immutable transaction evidence; refund request, submission and provider-confirmed refund are distinct. Revenue uses captured less confirmed refunds under an agreed recognition policy.
I10: Every state-changing business action has a durable audit record with actor, hotel, resource, reason, correlation ID and safe metadata; external effects dispatched after commit.

## 4. Target architecture

```mermaid
flowchart TD
  UI[Customer and staff clients] --> API[REST API and compatibility adapters]
  GW[Chapa] --> IN[Signed webhook inbox]
  API --> AUTH[Identity and authorization]
  AUTH --> CAT[Hotel catalog and room operations]
  AUTH --> BOOK[Booking and inventory commands]
  AUTH --> PAY[Payment and refund commands]
  AUTH --> OPS[Stay lifecycle and manager corrections]
  BOOK --> INV[Inventory allocator]
  OPS --> INV
  CAT --> INV
  BOOK --> DB[(Relational DB)]
  INV --> DB
  PAY --> DB
  OPS --> DB
  IN --> DB
  DB --> W[Outbox and reconciliation workers]
  W --> GW
  W --> MAIL[Notification adapters]
  DB --> READ[Reporting read models]
  API --> READ
```

Module boundaries: Identity/Access; Catalog; Inventory; Booking; Payments; Stay Operations; Reporting/Audit; Infrastructure adapters. Controllers validate/authorize and delegate; application commands own transactions; pure rules evaluate dates, money and transitions; Eloquent repositories/query services own persistence. No generic repository layer merely for abstraction. Payment provider adapter does network I/O, not reservation allocation. Reporting consumes canonical state/events, not writes. One relational primary database is authority; Redis/cache optional, never authority for availability.

## 5. Target logical model (additive migration, not final DDL)

- hotels: stable identity, timezone, lifecycle active/retired.
- users: authenticated identity; existing hotel_id for staff, role, account state; guest snapshots independent.
- room_types: hotel_id, stable code, display name, max guest capacity, rate policy; unique hotel/code.
- rooms: hotel_id, room_type_id, physical room_number unique within hotel, guest_capacity override only if required, service_state (in_service/out_of_service/retired), housekeeping_state (ready/dirty/inspection). Occupancy derived from active stay, not arbitrary manual state.
- bookings/reservations: stable ID, hotel_id, owner nullable, source online/walk-in, guest snapshot, dates, guests, room/type, quote (currency, nightly price, total, version), status, actual check-in/out timestamps, created_by. Retain existing intent as compatibility entity linked to at most one booking; target one logical booking from hold through stay. Avoid duplicate authoritative states.
- inventory_claims: one row per currently blocked room-night, unique (room_id, stay_date), hotel_id and booking_id or maintenance_block_id, claim kind hold/confirmed/maintenance, hold expires_at; FK and checks enforce exactly one owner and matching tenant. Historical release events go to audit; released rows removed from active table. Claim rows inserted atomically across whole stay. Maintenance planned as dated claims; emergency closure uses explicit remediation, never silently deletes a confirmed booking.
- payment_attempts (evolve payments): unique provider/reference, booking/intent, requested amount/currency, provider capture/refund evidence, state; durable idempotency records keyed actor/operation/key with request hash. Unique booking acceptance record ensures only one accepted capture; excess captures remain traceable.
- refunds: separate durable records with unique operation/reference, payment, amount, reason, state, provider evidence, timestamps; cumulative confirmed/pending refund limits enforced under payment lock.
- webhook_inbox: provider delivery ID if available, otherwise digest of signed raw payload plus provider; unique dedup key, status, retry metadata, redacted/encrypted payload as required; reference indexed.
- outbox: unique operation ID, type, payload reference, retry count, next_attempt_at, status; persisted with business transaction; queue polling/claim lease with recovery.
- audit_events: append-only business evidence, stable actor/resource IDs, tenant, before/after safe state, reason, correlation ID, timestamp. Access and retention controlled.

Keep DB constraints on provider references already present; inspect actual engine and migrations. Use FK restrict for historical financial dependencies, not indiscriminate cascade; tenant consistency via composite FK where feasible and tests otherwise. Index room/type/hotel, room-night uniqueness, booking owner/status, reference, due jobs and expirations. Choose production DB after confirming current deployment; concurrency tests must run on that engine, not only SQLite.

## 6. Inventory protocol and lifecycle

All allocators (online, walk-in, reassignment, maintenance, expiry, retirement) use the same protocol. Lock room rows in ascending ID order, then booking/intent and payment rows in a documented global order whenever a command needs all of them; workers must discover IDs without locking first, then lock in that order and revalidate. Bounded deadlock retry for local transactions only. Under room lock remove expired hold claims only after locking/revalidating owning booking and marking it expired; if scope spans multiple rooms, lock all first or retry. Confirmed claims never expire. Insert all nights in a single transaction; unique room-night constraint is final guard. On conflict retry another eligible room within bounded attempts, or return 409. Search is advisory; hold is authoritative. Avoid external I/O in transaction. Limit maximum stay and booking horizon to bounded configurable policy.

Booking states:
- held -> confirmed (valid capture/collection plus active claims)
- held -> expired/cancelled (release claims)
- confirmed -> checked_in (valid local dates, occupancy/housekeeping readiness and payment policy)
- confirmed -> cancelled/no_show (release eligible claims, evaluate refund obligation)
- checked_in -> checked_out (record actual checkout, release remaining future claims only under explicit early-checkout policy, mark dirty)
- checked_in -> extension/reassignment via explicit commands, not raw status edit.
- Terminal states are not reopened; correction/compensation recorded separately. No-show, late arrivals, extensions, emergency maintenance and early checkouts require explicit policy and audited handling.

Proposed checkout hold: 15 minutes, configurable, not a finalized requirement. Expiry job plus opportunistic expiry on allocation. Race between expiry and capture serialized on booking/room locks; default late capture after expiry enters refund/recovery even if room becomes free, unless owner approves an alternative rebooking policy. Never confirm against an expired or reassigned claim.

Physical operations: one actual active stay per room; late checkout must not permit overlapping physical occupancy. Check-in checks vacancy/ready state and valid date; overdue stays create alert, not automatic forced checkout. Manager override is a named corrective command with required reason and same invariants, not arbitrary status assignment. Emergency reallocation locks both rooms, preserves quote, and records audit.

## 7. Online booking and payment workflow

1. Customer submits idempotency key, hotel/type, dates, guests; server validates scope and computes exact quote.
2. Transaction: create held booking, claim all nights, persist payment attempt with generated provider reference and outbox initiate job; commit before external call. Response returns booking/attempt IDs and pending checkout status; compatibility adapter may synchronously execute initiation after commit within a bounded timeout, using the same durable attempt. Repeated request with same key/hash returns same operation; different hash returns 409.
3. Worker calls Chapa with stable reference; stores checkout URL or uncertain outcome. Timeout is not failure: query provider by reference, retry only if provider contract guarantees safe reuse. Never generate new reference blindly. Return URL fixed/allowlisted. If provider rejects definitively, mark failed and release hold per policy; if uncertain, reconcile and allow hold expiry.
4. Webhook verifies exact raw signature according to confirmed provider contract, validates minimal schema, durably stores deduplicated inbox entry, then acknowledges. Browser callback is not authoritative; status endpoint owner-scoped; callback can schedule verification, not mutate independent state.
5. Worker verifies provider status/reference, amount/currency and merchant/account where supported. On authoritative capture, transaction locks canonical rows in global order, records capture and checks claim validity. If valid, confirms booking and marks accepted payment atomically. If invalid/expired/unfulfillable or extra capture, records paid-unfulfilled and durable refund/recovery job. Mismatched amounts/currency/reference go to manual reconciliation; no booking confirmation.
6. Nonfinal provider events remain pending; verified terminal states do not regress because of stale events. Provider refund confirmation is separate from refund initiation. Notification via outbox after commit.
7. Scheduled reconciliation finds aged pending/unknown attempts, captures without fulfillment, refunds pending and dead-letter jobs; queries provider safely, applies same finalizer, alerts operations. A missing webhook cannot permanently strand a payment.

```mermaid
sequenceDiagram
  participant C as Customer
  participant B as Booking API
  participant D as Database
  participant W as Worker
  participant P as Chapa
  C->>B: Request booking + idempotency key
  B->>D: Atomic hold, attempt, outbox
  D-->>B: Commit
  W->>P: Initialize stable reference
  P-->>W: Checkout URL / uncertain
  W->>D: Persist result
  C->>P: Pay
  P->>B: Signed webhook
  B->>D: Durable inbox
  B-->>P: Acknowledge
  W->>P: Verify transaction
  W->>D: Lock, record capture, finalize or schedule recovery
  C->>B: Read booking/payment status
```

Payment states proposed: initiated, pending, unknown, captured, failed; refunds have requested/submitting/unknown/succeeded/failed independently. Fulfillment outcome: awaiting_payment, fulfilled, paid_unfulfilled, recovery_pending, resolved. Do not label a refund succeeded from transport-level success alone. Validate Chapa signature variant, retries, idempotency, verification and refund response semantics against actual provider contract before CP-03. No assumption of exactly-once delivery or provider idempotency.

## 8. Walk-ins and refunds

Walk-in: same allocator, snapshot guest contact without mutating an account, choose room, record authorized cash/verified transfer evidence, create booking and payment atomically, record collector/time and audit. Transfer verification mechanism is policy-dependent; unverified transfer cannot be represented as captured. If payment collection occurs before DB success, record recoverable evidence and reconcile; manual cash recovery is operational procedure.

Cancellation: calculate policy from booking and actor; release inventory and record cancellation/refund obligation atomically; submit external refund after commit. Customer must own booking; staff must be authorized for hotel and action; refunds constrained to original provider/method, remaining captured amount and booking policy. Refund after check-in or no-show requires explicit rule/authorization; no generic refund endpoint that leaves booking silently confirmed. Record refund in separate table and audit, never overwrite original capture evidence.

## 9. API and operational contracts

Keep existing routes behind adapters; canonical errors: 401 unauthenticated, 403 forbidden (or 404 for resource concealment), 409 inventory/state/idempotency conflict, 422 invalid input, 202 pending asynchronous operation. Stable error codes and correlation IDs; no raw exception or provider payload in client response. Validate bounded date ranges, page sizes, and inputs. Update frontend only after contract inventory, especially room capacity, room status, payment polling and cancellation. API role/tenant matrix and contract tests required.

Operational metrics: paid-unfulfilled count/age; overlapping active claims (must be zero); payment reconciliation lag; hold expiration lag; webhook signature errors, inbox retries; failed outbox jobs; state transition errors; booking latency. No customer identifiers as metric labels. Structured logs correlate booking ID, internal payment ID, provider reference (where safe), request/trace ID; redact contact data and secrets. Audit events distinct from diagnostics. Define alert threshold/SLO and backup RPO/RTO with owner, test actual restores and tenant isolation. Reports distinguish sold room-nights, occupied room-nights, capacity, net cash collected and accounting revenue; denominator/timezone definitions documented.

## 10. Migration and rollout

- CP-01: isolate identity and tenant policies, refund authorization immediate risk containment, token lifecycle, OAuth state, route throttles; add regression tests before changes. Restrict public exposure until critical defects fixed.
- CP-02: additive columns/tables and inventory service; inventory backfill dry run detecting overlaps, missing room numbers/types, ambiguous guest counts, active/retired status, quote mismatches. Do not silently invent historical facts. One write authority during cutover; pause affected writes or use reviewed dual-write/verification, never two independent allocators. Preserve existing IDs; verify shadow comparisons. CP-02/03 integration must not expose incomplete payment flow: feature flag or maintenance window until compatible.
- CP-03: durable payment initiation/finalization/inbox/outbox/refunds and reconciliation; classify legacy payment records with provider evidence, do not blindly replay refunds. Confirm provider sandbox and migration plan. 
- CP-04: controlled operational transitions, guest identity separation and archival; update API adapters/report semantics.
- CP-05: instrumentation, alerting, retry/dead-letter runbooks, restore rehearsal.
- CP-06: CI, actual-engine concurrency/failure tests, migration rehearsal, frontend contract verification, release/rollback runbook. Schema expansions before cutover; destructive cleanup separate approved release. Rollback must preserve financial evidence and never re-enable unsafe writer.

Per checkpoint: branch, focused changes, regression tests, evidence, independent Codex review, address findings, owner approval then merge. No subsequent CP starts before prior review gate unless owner changes workflow. Each checkpoint has its own acceptance contract and rollback notes.

## 11. Acceptance matrix

| Scenario | Expected |
|---|---|
| Cross-account refund; cross-hotel staff resource | denied; no provider call or mutation |
| Deactivated/unverified account using existing token | denied across protected APIs |
| OAuth invalid/missing state | rejected, no token |
| 100 concurrent bookings for one room/night | at most one active claim and successful allocation; no partial claims |
| Online vs walk-in vs maintenance contention | same uniqueness and locking protocol |
| Adjacent stays | both sellable; actual check-in waits for readiness |
| Three guests vs capacity two | validation fails; no payment |
| Same idempotency key repeated / changed payload | same result / conflict |
| Provider initiation timeout after external success | stable attempt remains; reconcile, no blind duplicate |
| Callback before webhook, duplicate/out-of-order webhook | one accepted capture and one booking; no state regression |
| Payment arrives after expiry / extra capture | captured evidence persists; refund/recovery tracked |
| Invalid signature, wrong amount/currency | no confirmation; safe rejection or reconciliation |
| Refund timeout / duplicate request | no duplicate refund; pending/unknown reconciled |
| Walk-in failure creating payment | no partial booking/claim; collection evidence reconciled |
| Check-in after check-out date, occupied/dirty room | denied or explicit approved exception |
| Manager arbitrary terminal-state change | denied; authorized correction audited |
| Room/user/hotel retirement | history and audit retained |
| DB crash between transaction commit and job dispatch | outbox recovers |
| Backup restore | verified against agreed RPO/RTO; no unauthorized tenant access |

CP-00 exit gate: owner/Codex review confirms business rules, state transitions, lock order, schema constraints, financial recovery, migration/compatibility risks and test matrix; unresolved decisions recorded. No implementation tests executed for design-only checkpoint.

## 12. Owner decisions and open questions

Proposals, not approved facts: 15-minute hold; same-day turnover subject to housekeeping; 1 room per booking; one hotel per staff account; full payment before confirmation except approved staff collection; late captures default to refund/recovery; no arbitrary overrides; room-night claims rather than interval-only locks; retain Laravel and existing database until deployment verified. Decide: cancellation/refund window (existing code uses 24h after payment; do not preserve blindly), no-show cutoff, late/early check-in and extension, partial payment/deposits, transfer verification, hotel-local timezones/check-in times, housekeeping responsibility, room number/type migration, rate/currency/fees/tax, historical retention/privacy, reporting revenue recognition, max stay/horizon, SLO/RPO/RTO, Chapa provider contract and deployed DB. Scope of customer/staff account role overlap, global superadmin refund powers and multi-hotel staff membership also require explicit decision if needed. Resolve relevant policy before implementing affected CP; unresolved rules must fail closed rather than guessed defaults.

## 13. Independent review request

Review this document against main and the proposed branch. Seek counterexamples, not stylistic changes. Check all writers including manager, admin, scheduled jobs and legacy routes; lock order and room-night constraints; expiry/capture race; outbox/inbox crash boundaries; provider refund ambiguity; data migration and API contract compatibility. Verify source claims, especially final migrated foreign keys and existing unique transaction reference. Flag issues by severity with path/section, scenario, proposed correction and regression test. Do not implement changes during review. Return APPROVE or REQUEST_CHANGES; list unresolved owner decisions separately.
