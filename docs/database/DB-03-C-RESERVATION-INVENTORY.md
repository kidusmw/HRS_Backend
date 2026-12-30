# DB03-C — Reservation, inventory and stay lifecycle

Status: logical design draft; RC4-R01 timing interpretation owner-approved; physical and behavioral qualification pending. Baseline `8f9a24ea3160edbf6597132fa93f80b490e49eb2`. Frozen DB01-RC4 D01–D05 and DBI01–DBI05 control. No code, DDL, provider calls or database changes.

## 1. Source and compatibility

Read baseline CreateReservationIntentAction, InitiatePaymentForIntentAction, HandleChapaWebhookAction, ChapaSettlementRules, Reservation/ReservationIntent/Room models and A/B source register. Legacy online intent is pending for 24h and holds no exclusive room; fulfillment chooses room later. Walk-in writes room-linked reservation and collection; BookingInventory uses inclusive overlap, check-in guard checks occupancy regardless of overdue departure. Current availability groups free-text type and minimum price; guest/price/alternate allocation CP04 holds remain. Do not enable half-open semantics in only one writer or treat the old pending status as a new paid/held state. All entry points must cut over to one allocator together. Preserve old API until reviewed version/adapters and frontend coordination; no independent legacy allocator.

## 2. Logical dictionary

Types: ID stable BIGINT, opaque ref random externally exposed identifier, local date, local time, UTC instant, money exact integer minor units. New required fields are not guessed for legacy rows. All tenant-scoped FKs match hotel; room/type/quote/capture identities cannot cross hotel. Immutable fields are not updated by business commands.

| Entity | Field(s) | Contract |
|---|---|---|
| reservations | id, public_ref, hotel_id | required stable identity, hotel owner; preserve existing reservation ID |
| reservations | customer_id nullable, source, created_by_actor_id | online authenticated customer required; walk-in snapshot and authorized staff actor; customer may be null only legitimate walk-in/historical case; no login account synthesized |
| reservations | room_id, booked_room_type_id | current assigned room and immutable booked type, same hotel; assignment may change only by approved D05 command, never quote rewrite |
| reservations | check_in_date, check_out_date, guest_count | required immutable hotel-local labels, 1–30 nights, arrival 0–365 days ahead inclusive at booking; guests positive <= validated room max_guests |
| reservations | timezone_snapshot, check_in_time_snapshot, check_out_time_snapshot, scheduled_check_in_at, scheduled_check_out_at, no_show_at | immutable applicable IANA zone, wall times and resolved instants; no-show at first night's scheduled checkout; historical unknowns not fabricated |
| reservations | quote_id, accepted_capture_id nullable | exact matching quote, at most one accepted capture; no accepted capture until settlement and eligibility established; D |
| reservations | status, created_at, updated_at | held/confirmed/checked_in/checked_out/cancelled/expired/no_show; proposed internal preparation phase below not a customer-visible hold |
| reservations | hold_start_at, expires_at, duration_seconds | immutable once activated, required for online held; null for genuine walk-in or historical unknown, never confirm a pending online claim with null deadline |
| reservations | actual_check_in_at, actual_check_out_at, terminal_at, terminal_reason | only actual recorded business instants, nullable until occurred; state guards, no scheduled-time substitution |
| reservation guest snapshot | reservation_id, guest_name, guest_email, guest_phone, special_requests | one snapshot, no independent login authority; minimum necessary PII; D06 anonymization after terminal and resolved +30 days, subject to evidence holds |
| reservation quote | id, reservation_id, hotel_id, currency, total_minor, quoted_at, rate_revision, policy_revision | immutable exact ETB positive total for new sale; historical zero amount preserved separately, no synthetic capture; no repricing |
| quote nights | quote_id, stay_date, amount_minor | one per billed date, sum exact total; immutable nightly allocation; historical total divided deterministically as CP06 report contract only when required, not falsely observed nightly rate |
| room_allocations | id, hotel_id, room_id, start_date, end_date, reservation_id nullable, maintenance_block_id nullable | exact owner XOR; half-open positive interval; one claim per active owner, reciprocal exact tenant/room/interval identity; no claims for terminal owner |
| maintenance_blocks | id, hotel_id, room_id, start_date, end_date, status, reason, actor_id, created_at, ended_at | explicit planned dated block, positive interval, active reciprocal claim; cancellation/end audited; indefinite service restriction separate B |
| assignment history | reservation_id, previous_room_id, new_room_id, actor_id, reason, changed_at | append-only same-hotel transfer record; initial assignment fact retained; logical event may use audit ledger; no extra mutable inventory owner |
| legacy mapping | source_table, source_id, canonical_id nullable, disposition, evidence_ref | stable unique legacy source ID; proven merge/association only; quarantine ambiguous records, retain raw protected evidence and reason |

Quote night allocation is exact; for uniform new nightly rate multiply using checked integer arithmetic, reject overflow; no tax/discount/deposit engine. CP06 reporting distributes stored total over billed dates with deterministic remainder where historical nightly evidence absent, explicitly labeled derived. D01 max horizon pertains to arrival; checkout may extend beyond horizon by up to approved stay duration. Immutable calendar and scheduled-instant snapshots preserve cancellation/no-show policy after hotel changes. DST gap/fold handling proposed conservative: reject ambiguous/nonexistent new contractual boundary unless explicit valid resolution policy qualified; no silent offset selection. No historical reinterpretation of dates/instants.

## 3. RC4-R01 — exact commit-time constraint and proposed resolution

D02 approves a 15-minute hold starting at committed allocation, not request arrival, transaction start, or payment initialization. PostgreSQL clock_timestamp() is statement-time wall clock, not proof of COMMIT time. PostgreSQL 16 commit timestamp functions require track_commit_timestamp; [Neon compatibility](https://neon.com/docs/reference/compatibility) explicitly states that parameter is unsupported. [PG16 functions](https://www.postgresql.org/docs/16/functions-info.html). Documentation checked 2026-12-30; no actual Neon connection or parameter changes. Exact commit-time anchoring cannot be assumed on the chosen host.

**Owner-approved bounded interpretation (2026-12-30, proceed following explicit recommendation):** start the immutable customer hold once the database has observed a committed exclusive allocation and atomically activated it, using a post-allocation-commit database wall-clock sample under locks. This is not the literal original commit instant; it is at or after it. Do not present a provisional claim as a usable hold. Proposed sequence:

1. Prepare in transaction: reserve exclusive room claim with same reciprocal ownership/exclusion, snapshot quote/policy and durable idempotency record. Internal preparing phase is not a payable reservation. No external initiation, accepted capture or customer countdown. Persist preparation recovery identity and bounded internal abandonment deadline (implementation bound to qualify, not a customer hold).
2. After durable commit is observable, a second short transaction locks room/reservation in global order, verifies preparation ownership/current policy, samples PostgreSQL wall clock after all locks, sets hold_start_at once and expires_at = start + configured duration, transitions to held and creates attempt/outbox. Activation timestamp is sampled before the second commit, not claimed to be that commit time. If preparation expired or claim released, reject activation and return a fresh-checkout requirement, never restore it. Lost prepare/activate response recovered by original idempotency key and committed row, not a second claim. A delayed original commit may exhaust preparation bound; fail before publishing a hold rather than shorten an announced interval.
3. After activation commits, re-read authoritative DB time and return immutable absolute expiry plus remaining duration; if already expired, return expired and do not initiate checkout. Delayed response does not reset the hold; UI displays actual remaining time. This cannot guarantee 15 minutes from receipt under arbitrary network/commit delay, and is not represented as such.
4. A bounded cleanup or opportunistic competitor may release abandoned preparations under the same locks; never expire a live published hold before its immutable deadline. No provider work on unactivated/abandoned preparation. Activation and expiry serialize. If prepare committed but activation failed, recover/abort by durable identity; no indefinite claim. No distributed lock or recurring minute job.

This adds only a short internal preparation phase and one local activation transaction, not an additional product reservation status or a new externally advertised grace period. It avoids reducing the interval by time spent before the initial allocation commit, but the post-commit anchor may extend total inventory reservation relative to the original strict commit wording. Exact commit anchoring, or guaranteeing a full 15 minutes from customer receipt, cannot be promised on Neon using the documented primitives. The alternative is a single final pre-commit timestamp, simpler but can shorten the post-commit interval during commit delay; not recommended and not silently adopted. A different hosting/DB feature is outside the free-tier scope unless separately selected.

RC4-R01 is resolved at logical-policy level by the owner-approved post-commit interpretation. Physical/behavioral qualification remains mandatory and no activation implementation is authorized by this documentation decision. Validate delayed lock and commit, delayed response, lost response before/after each commit, competing activation/expiry, stale response, duplicate idempotency, crash/abandoned preparation, exact deadline equality, clock rollback/forward handling and provider spy proving no dispatch for preparation. Return actual remaining time; never extend an already active hold. DB04 must select short transaction/clock/timeout constraints and prove no acceptance after decision deadline; a delayed confirmation commit after a valid locked decision requires explicit linearization and test, not a claim wall-clock check proves commit timestamp.

## 4. Commands and guards

| Command | State transition / atomic effect |
|---|---|
| create/activate online hold | validate current authority, hotel policy, dates, capacity, exact quote and room; exclusive claim first, timing per owner-approved section 3; persist audit/idempotency |
| collect walk-in | verified/attested full cash or transfer collection, exact quote and eligible claim; atomically confirmed with accepted collection and audit; external cash/transfer already received but DB failure requires discoverable recovery |
| confirm | held -> confirmed only after exact verified capture, no conflicting refund, reciprocal claim, clock strictly before expires_at after all locks; preserve capture independently on failure |
| expire | held -> expired only when DB clock >= expires_at; remove owner claim atomically; capture/attempt recovery remains; no automatic rebook |
| cancel held | authorized -> cancelled, release claim, preserve outstanding attempt/recovery; late capture recovery separate |
| cancel confirmed | pre-occupancy only, D04 reason/time/actor; release claim plus owed refund obligation and audit in same transaction |
| check in | confirmed -> checked_in, booked arrival date or permitted late window; early same-date authorized exception; before no_show_at, physical vacancy and clean/operational room; exact accepted settlement, no unresolved external refund |
| declare no-show | confirmed, no arrival, DB clock >= snapshot no_show_at; authorized staff; release claim, no ordinary refund |
| check out | checked_in -> checked_out; actual departure, dirty housekeeping, release remaining allocation; voluntary early checkout no ordinary refund |
| reassign | manager-authorized compatible same-hotel room before occupancy; lock old/new rooms ascending, check capacity and unclaimed interval, atomically swap reciprocal claim and assignment, preserve dates/type/quote/history |
| extend stay | separately quoted/settled reservation for additional nights if available; adjacent half-open claim; original stay unchanged, explicit coordinated checkout/check-in and readiness under D05; no automatic double occupancy or bypass |
| maintenance/retire | affected room locked; do not insert overlapping active claim; reconcile existing bookings through named commands; if occupied, prevent new arrivals without evicting, preserve physical state and emergency workflow |
| terminal correction | never reopen; append audited correction/recovery without rewriting original quote/dates/accepted capture |

Confirmation decision strictly earlier than expiry; equality is expired. No-show declaration does not run automatically; late check-in at or after cutoff denied. For hotel-caused pre-check-in cancellation refund full; ordinary customer cancellation at least 24 hours before scheduled instant full, otherwise zero; record reason and eligible amount, D04. Post-check-in disruption manual authorized financial resolution, no automated partial policy. Reservation status never directly assigned by admin override.

## 5. Allocation and lock model

Discover IDs without locks; acquire affected rooms sorted, reservations sorted, attempts/captures sorted, refund/recovery locks in order; revalidate all identities/tenant/state/time after lock, restart bounded local transaction if discovery changed. Include current actor authority and policy/rate snapshot locking without reversal (B/DB04 lock graph). Active reservation/maintenance exact reciprocal claim; half-open [start,end) exclusion per physical room. Active checked-in reservation continues to own its booked interval and physical occupancy until actual checkout even when date interval passed. Future sale separate from immediate readiness. Maintenance/room restriction must not erase or override an existing claim. Expired conflicting hold can be removed only by shared locked expiry, not WHERE filtering followed by conflicting insert. Stale claims can conservatively reduce displayed availability; never promise a room based on cache. Read availability is a candidate, not allocation. DB exclusion and unique checked-in final guards; READ COMMITTED, safe local retries only, no external calls under locks. Legacy inclusive predicates remain until coordinated cutover.

## 6. Legacy mapping and tests

Preserve reservations IDs, room/user links, dates, guests, special requests, walk-in flag, stored totals and statuses as source evidence. Date-only historical data not converted to actual instants. Missing guest count in legacy online intent, mismatch between intent and reservation totals/dates/room type, unknown or zero price, overlap, invalid dates and orphaned/ambiguous links quarantined; no default guest count/room assignment or rate invention. Payment links may connect intent/reservation only if validated identity/amount/tenant and explicit provenance. Pending legacy intent without claim never automatically becomes held; settle/recover unresolved outcomes before migration. Retain source payment status separately as historical projection, not proof. Map existing checked-in evidence to physical occupancy including overdue; multiple checked-in rows quarantine; unknown cleaning blocks arrival. CP04/CP03 holds stay open.

Acceptance ledger: adjacent nights vs overlap/containment/maintenance; concurrent online vs walk-in and online vs online; same-day/30/365 bounds, leap dates and hotel-zone DST; capacity and quote changes, mismatched guest/price; stale claim reuse, deadline equality and capture lock blocked past expiry (F02); cancellation/refund atomicity, no-show exact cutoff, early check-in authority, dirty room, overdue guest, early checkout, reassign races across rooms/tenants, extension and terminal reopen; audit failure rollback; crash/replay and source migration ambiguity. Use independent connections, persisted row/claim/audit oracles, SQLSTATE and provider spies; no actual tests run in this document phase.

## 7. ERD

```mermaid
erDiagram
  HOTELS ||--o{ RESERVATIONS : scopes
  USERS o|--o{ RESERVATIONS : owns
  ROOMS ||--o{ RESERVATIONS : assigned
  RESERVATIONS ||--|| GUEST_SNAPSHOT : records
  RESERVATIONS ||--|| QUOTE : fixes
  QUOTE ||--|{ QUOTE_NIGHTS : allocates
  RESERVATIONS o|--o| ROOM_ALLOCATIONS : active_owner
  MAINTENANCE_BLOCKS o|--o| ROOM_ALLOCATIONS : active_owner
  ROOMS ||--o{ ROOM_ALLOCATIONS : claims
  RESERVATIONS ||--o{ ASSIGNMENT_HISTORY : records
```

Owner XOR and exact reciprocity are explicit beyond diagram. Historical exceptions may lack complete evidence; segregate rather than weaken new write constraints. No DB03 approval or physical implementation claim.
