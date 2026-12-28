# StayFinder V1 — DB-01 PostgreSQL architecture reconciliation

**Version:** 1.0-rc1 | **Date:** 2026-12-28 | **Disposition:** REVIEW CANDIDATE, NOT FROZEN
**Scope:** documentation only. This specifies the future database target, not permission to modify the current application, release payments, deploy infrastructure, or merge. The V1 scope freeze remains controlling for ongoing CP stabilization. No new product features or Rust migration are introduced by this specification.

## 1. Decision and provenance

Use one PostgreSQL relational primary database (Neon target), initially PostgreSQL 16, behind the Laravel modular monolith and REST API. Use a shared transactional inventory allocator, a single canonical reservation, immutable financial evidence, and explicit recovery. The tested prototype justifies the selected mechanisms; it does not establish full application correctness or a production-ready schema.

Pinned sources:
- [CP-00 system design at main](https://github.com/kidusmw/HRS_Backend/blob/8efd6b8da51832c0cdb2723429491c58cb30ec8e/docs/modernization/CP-00-system-design.md). Its room-night-row proposal is superseded for the future model by the tested interval exclusion; invariants I01–I10 remain.
- [Develop baseline](https://github.com/kidusmw/HRS_Backend/tree/67f195d63e7629ff8317453a84a6d2d5bc9c55ec), including CP02–CP05 stabilization records and V1-SCOPE-FREEZE. CP03/04 partial integration is not full approval.
- [CP06 reporting candidate](https://github.com/kidusmw/HRS_Backend/blob/cb18d209deb843df20e55661470c4ab83ef66e56/docs/stabilization/CP06-REPORTING.md), read-only snapshot; not merged at inspection. D GREEN candidate, not a claim of completed CP06.
- [DB-00 exact tested head](https://github.com/kidusmw/HRS_Backend/tree/34d307f4644b4db1a7b10ba34193c12a4996ff92/docs/database/db00-r03), separate qualification branch. R02 catalog reconstruction + R04 bounded expiry patch; direct Neon schema db00_r04 equivalent clone, not a full production migration.
- [Final run 52308449168](https://github.com/kidusmw/HRS_Backend/actions/runs/52308449168), 29 passing assertions: 5 local races, 16 extended, 3 restore, 5 direct Neon races. [Neon evidence](https://github.com/kidusmw/HRS_Backend/actions/runs/52308449168/artifacts/18054423383), [extended evidence](https://github.com/kidusmw/HRS_Backend/actions/runs/52308449168/artifacts/18055986803), [local evidence](https://github.com/kidusmw/HRS_Backend/actions/runs/52308449168/artifacts/18056215352); short-lived CI artifacts. Original R01 failure records preserved. Earlier [R03-C run](https://github.com/kidusmw/HRS_Backend/actions/runs/52303115678) reproduced premature expiry; [R04 run](https://github.com/kidusmw/HRS_Backend/actions/runs/52304690855) verified correction.
- Prior Claude and Codex DB-00 reviews returned REQUEST_CHANGES; Codex's supplied executive review reported corrected prototype and migration failure. The complete external Codex DDL/evidence bundle was not available for independent comparison; do not equate this prototype with that bundle or call this a new independent review.

## 2. Boundaries and ownership

One database, one write authority per aggregate. Module commands own transactions; Laravel repositories/query services handle persistence. Inventory service is called by online, walk-in, maintenance, expiry, cancellation, retirement and any later reassignment. Payment adapter never chooses rooms. Authorization is centralized at authenticated command entry and revalidated under lock; database FKs provide structural tenant checks, not full authorization. Reporting reads canonical rows; it cannot mutate booking/payment state. No distributed lock, microservice, event sourcing, RLS, partitioning, sharding, new gateway, multi-room cart or new product behavior in V1. Cache is not an availability authority.

```mermaid
flowchart TD
  Client[Customer / Staff] --> API[Laravel REST commands]
  API --> Auth[Identity and tenant policy]
  Auth --> Inv[Shared booking / inventory allocator]
  Auth --> Pay[Payment and stay commands]
  Inv --> PG[(PostgreSQL primary)]
  Pay --> PG
  Provider[Chapa] --> Inbox[Verified webhook inbox]
  Inbox --> PG
  PG --> Worker[Outbox / reconciliation workers]
  Worker --> Provider
  PG --> Reports[Read-only reports / audit]
  Worker --> Storage[R2 media adapter - separately qualified]
```

## 3. Logical data contract (not physical migration)

Use BIGINT keys to preserve existing identities, opaque random external references where appropriate, integer minor units with explicit currency, hotel-local DATE stay boundaries, TIMESTAMPTZ UTC instants. Explicit TEXT/CHECK lifecycle values in representative prototype; DB-04 selects final Laravel-compatible physical definitions. Never infer historical facts from nulls or mutable prices.

| Domain | Proposed authoritative entities / constraints |
|---|---|
| Identity and tenant | users, hotels, personal_access_tokens; active/verified state, trusted hotel scope, unique normalized identity policy; staff assigned one hotel unless future approved requirement. Guest snapshots are not accounts. |
| Catalog | room_types, rooms with physical room_number unique per hotel, capacity, serviceability, housekeeping; hotel timezone and operating policy. Retire rather than delete referenced entities. |
| Booking | reservations from held through terminal state; hotel, nullable customer owner, staff actor/source, guest snapshot, room/type, immutable quote/rate version, date/guest/amount/currency facts, expiry, actual check-in/out. Legacy intents become compatibility mapping, not separate authority. |
| Inventory | room_allocations for active intervals; reservation or maintenance_blocks exact owner, composite tenant/room/date reciprocal deferred FKs; GiST exclusion per physical room; one checked-in stay per room partial unique index. |
| Financial | payment_attempts (durable initiation/reference), payment_captures (immutable verified evidence), refunds (independent operations), provider_refund_observations (immutable unsolicited evidence), financial_recovery (durable discoverable work). At most one accepted capture via partial unique index and reciprocal exact settlement FKs. |
| Reliability | idempotency records (actor, operation, key, hash, result), webhook_inbox (verified delivery identity), transactional outbox (durable operation, lease, retry, failure), recovery work. Exact tables/worker state in DB-03/04; do not treat prototype queue as completed implementation. |
| Audit and reports | append-only audit events, safe actor/resource/correlation references, explicit retention; reports derived from canonical state. Preserve existing settings, attendance, notifications, media, reviews, backup/alert behavior subject to V1 scope and migration inventory. Media metadata stores object identity; bytes on R2 only after separate qualification. |

```mermaid
erDiagram
  HOTELS ||--o{ ROOMS : contains
  HOTELS ||--o{ RESERVATIONS : scopes
  ROOM_TYPES ||--o{ ROOMS : classifies
  ROOMS ||--o{ ROOM_ALLOCATIONS : claims
  RESERVATIONS o|--o| ROOM_ALLOCATIONS : active_owner
  MAINTENANCE_BLOCKS o|--o| ROOM_ALLOCATIONS : active_owner
  RESERVATIONS ||--o{ PAYMENT_ATTEMPTS : attempts
  PAYMENT_ATTEMPTS ||--o{ PAYMENT_CAPTURES : evidence
  RESERVATIONS o|--o| PAYMENT_CAPTURES : accepted_only
  PAYMENT_CAPTURES ||--o{ REFUNDS : obligations
  PAYMENT_CAPTURES ||--o{ PROVIDER_REFUND_OBSERVATIONS : evidence
  PAYMENT_CAPTURES ||--o| FINANCIAL_RECOVERY : recovery
```

Allocation owner XOR is mandatory; diagram's two optional owner edges do not mean both may be null. Active reservation/maintenance requires exactly one matching claim; inactive requires none. Tenant-matched composite FKs prevent dangling or cross-hotel associations; nulls must be explicitly constrained where MATCH SIMPLE would bypass enforcement. Accepted capture amount/currency and reservation identity must match quote; accepted evidence cannot be reassigned. Extra/mismatched captures remain visible, not silently discarded. Historical financial links RESTRICT; no cascade erasing evidence. Application DB role cannot disable triggers, alter schema, truncate history or modify immutable evidence; migration identity separate. Direct R04 test role was narrowly granted insert and column-update access; this is not a production grants design.

## 4. Invariants and qualification ledger

| ID | Rule / enforcement | Evidence and limit |
|---|---|---|
| DBI01 | Half-open [in,out) active claim exclusion; positive dates, one exact owner, reciprocal FK | R02 SQL overlap/adjacent/maintenance and owner reassignment; R03-A/B real overlap race. CP04 legacy inclusive conflict remains until explicit cutover. |
| DBI02 | Physical occupancy separate from future sellability; partial unique checked_in per room | R03-A/B real adjacent-stay check-in race; housekeeping, capacity, dates and serviceability require application tests. |
| DBI03 | Guarded state machine; expiry uses wall clock and cannot occur early; no terminal reopen | R04 early rejection, due expiry, early cancellation, clock boundary and restored guard. R03-C two expiry races locally. |
| DBI04 | Immutable quote, date and expiry; exact capture settlement and one accepted capture | R02 sequential tests; R03-A/B opposing refund/acceptance races. Full nightly snapshot and guest/capacity policies not in prototype. |
| DBI05 | Capture persisted independently of fulfillment; immutable provider refs/amount, recoverable unaccepted balance | R02 evidence guard, R03-C failed fulfillment with retained capture/work. Provider delivery, worker crash and idempotency still unqualified. |
| DBI06 | Refund obligation serialized, nonfailed obligations cannot exceed capture; provider-scoped successful ref unique | R02 duplicate/reference/cap checks, R03-A/B competing refund. Assumes single provider namespace; merchant/account scope must be confirmed. |
| DBI07 | Active booking cannot take canonical full refund; unsolicited verified evidence preserved and check-in blocked while unresolved | R02 observed evidence and recovery view; actual reconciliation and authorized resolution pending. Partial refund policy not implicitly approved. |
| DBI08 | History retained; no destructive cascades, financial immutable evidence; restricted role | R03-C delete/privilege probes. Full retention, archival, PII erasure and production grants unqualified. |
| DBI09 | Atomic business transition + audit + durable outbox, idempotent actor/operation/key | CP-00 design obligation, not implemented by prototype. |
| DBI10 | Tenant scope and immutable guest/account separation | R02 structural cross-hotel FK check only; full app-level authorization, tenant isolation and guest identity remain CP/DB-02 gates. |

Qualified mechanisms are engineering evidence, not independent approval. Sequential R02 tests, failed probes and extended suites overlap in coverage; do not add their counts into a fictitious total. Final 29 assertions are exactly the three CI jobs' tested scope. Neon proved five direct races under READ COMMITTED with distinct SQL pg_backend_pid values, pg_blocking_pids evidence, exact SQLSTATE and persisted rows. Local restore used btree_gist preinstalled and same-cluster role; no Neon PITR or R2 recovery claim.

## 5. Lifecycle and concurrency protocol

| Transition | Guard / atomic action |
|---|---|
| create -> held | Authorized, quote/guest capacity/date/service policy checked; create reservation + full allocation; persist attempt and durable initiation record. |
| held -> confirmed | Current hold unexpired at decision time, exact verified capture/approved collection, matching claim and quote; no conflicting refund; link accepted capture atomically. |
| held -> expired | Deadline reached using database clock; clear owner link and remove active claim same transaction; captures remain recoverable. |
| held -> cancelled | Authorized cancellation, release claim atomically; discover any payment outcome and compensate under policy. |
| confirmed -> checked_in | Valid local stay policy, physical vacancy, room ready and serviceable, accepted collection, no unresolved external refund, authorized actor; actual timestamp and audit. |
| confirmed -> cancelled/no_show | Authorized policy, release allocation, record refund obligation if eligible. |
| checked_in -> checked_out | Actual checkout and housekeeping update; release claim with explicit early checkout policy, preserve historical booked dates. |
| terminal -> other | Denied; correction/compensation is a named audited command, not arbitrary status assignment. |

Date amendments and hold extensions are prohibited in the tested prototype. Future operational reassignment/extension requires explicit reviewed command, quote/capacity checks and atomic allocation swap; not approved for implementation now. Current occupancy remains a separate condition even after scheduled checkout.

Global command lock order: discover IDs without locks; lock affected room rows ascending, then reservation IDs ascending, then attempts/captures ascending, then refund/recovery records. Revalidate after lock; if discovery changes, restart bounded local transaction. All writers participate, including legacy adapters, scheduled jobs and staff overrides. Trigger guards serialize reservation then capture; commands must not reverse order by accepting capture first. Exclusion and unique constraints are final protection, not replacements for ordered locking or room policy. READ COMMITTED explicitly; do not assume repeatable-read snapshots or external calls under locks. Bounded retries of whole local transaction for 40P01 and appropriate retryable conflicts; distinguish inventory 23P01 / 409 and invalid state 23514 from transient retry. Never retry a provider call merely because local transaction rolled back. The synthetic deadlock retry demonstrates mechanism, not complete production deadlock freedom. A hold decision must revalidate clock after required locks; long transaction commit timing and capture-lock wait boundary need application protocol qualification.

## 6. Payment, refund and recovery protocol

1. In local transaction reserve room, persist exact immutable quote, attempt with stable merchant reference and outbox; commit before any external initialization. Idempotency key scoped to actor/operation; same hash returns existing result, changed hash -> 409. Provider initialization outside transaction; uncertain timeout remains unknown and must be reconciled by authoritative reference. Never invent a new reference to retry an uncertain payment.
2. Signed webhook verification and deduplicated durable inbox before acknowledgement; browser callback is advisory. Unified verification worker validates exact reference, amount, currency, merchant/account/mode and signature contract. Pending is not failed. Provider calls outside DB transaction.
3. Commit verified capture and recovery/discovery record before attempting fulfillment. Separate local transaction locks room/reservation/capture in order, revalidates hold, links exact accepted capture and confirms atomically, or leaves evidence for recovery. Duplicate/late/unfulfillable capture is not lost. A failed local finalization cannot roll back the previously committed capture. This refines CP-00 section 7's ambiguous single transaction.
4. Expired/unfulfillable or extra captures require recovery/refund (default proposal: no auto-rebooking). Record provider mismatch for authorized reconciliation; never overwrite historical price or fabricate provider success.
5. Authorized cancellation and refund obligation committed locally; submit outside transaction using stable operation identity. States requested, submitting, unknown, succeeded, failed; unknown consumes capacity until definitive outcome. Provider success alone is not booking-state authority. Confirm refund via verified evidence; no blind retry after uncertain submission. Distinguish merchant operation key, provider payment reference, provider refund reference, and account scope. Preserve raw verified unsolicited refund as immutable observation before reconciliation; prevent further check-in while unresolved. Do not erase evidence or force checkout to make ledger balance.
6. Recovery workers discover aged pending attempts, captures without accepted fulfillment, unknown refunds and unmatched observations; use durable claims/leases and bounded retries, explicit manual escalation. Reconcile accepted capture/refund ledger and operational status; durable completion rules and worker crash/idempotency tests required in DB-03/05. No provider traffic now.

Walk-in uses same allocator and guest snapshot, authorized staff collection evidence with collector/time; no payment/guest account creation outside appropriate transaction. External or cash collection preceding DB success needs operational recovery. No real Chapa operations until frozen provider contract and integration gates pass.

## 7. Reporting, security and operations

Preserve CP06 existing API booked-revenue meaning: stored reservation total allocated to billed stay nights with deterministic minor-unit remainder distribution; not cash receipt or realized revenue. Separate booked nights from physical occupancy and sellable inventory. Captured less provider-confirmed refunds is a separate financial ledger measure by currency; never sum across currencies or reprice historical records. Preserve current report semantics during migration unless explicitly versioned/approved. Document timezone, eligibility, recognition and denominator definitions in DB-03. Existing last-activity proposal means last observed successful retained login, not presence; do not synthesize timestamps.

Use tenant authorization at command and query boundary; do not grant runtime owner/migration credentials. Separate app direct/pooled connection modes: migrations and administrative qualification direct, ordinary runtime pooled only after Laravel session/search_path, TLS, transactions and connection reuse tested. No unqualified custom search_path/session dependencies. Bind credentials through platform secrets; no credentials in Git. Temporary R03 test role disabled after passing; remove STAYFINDER_DB00_R03_URL from GitHub. Any future Neon run requires re-authorized restricted role and secret, not an automatic rerun with disabled credential. Free-tier demo constraints are not capacity/SLO proof; monitor compute, storage and egress. Region selected by sandbox provider, not final latency/hosting decision.

Audit safe metadata and immutable history; no raw PII/provider secrets in logs. Metrics: allocation conflicts, overdue stays, expired hold lag, reconciliation age, paid-unfulfilled count, refund uncertainty, job failures, backup/restore outcomes. Define RPO/RTO and retention separately. Local dump/restore proved ten synthetic tables with constraints and triggers, explicit btree_gist precondition; actual provider restore, independent role bootstrap, encrypted retention and R2 object restore remain separate.

## 8. Owner policy ledger — proposed defaults, not silent product changes

| Policy | Proposed V1 disposition / blocking question |
|---|---|
| D01 Dates and booking | Half-open nights, one physical room per booking, bounded stay/horizon; owner confirms check-in/out times, horizon and timezone policy. CP04 inclusive legacy conflict not silently changed. |
| D02 Holds and late capture | 15-minute configurable hold; no automatic rebook after expiry; refund/recovery late capture. Owner confirmation required before changing current checkout duration. |
| D03 Settlement and walk-in | Full verified payment before online confirmation, authorized recorded collection for walk-in; no new deposit/pay-later product; define permitted zero-rate booking (legacy allows zero; prototype positive-only), bank transfer verification and any exception. |
| D04 Cancellation/refunds | Owner approves cancellation window, partial refund eligibility, post-check-in/no-show refunds and override authority. Full refund restriction and external observation model are provisional design choices, not commercial policy. |
| D05 Operational exceptions | Explicit no-show cutoff, early checkout, emergency closure, reassignment/extension. No arbitrary overrides; deny unapproved changes. |
| D06 Historical/tenant policy | Preserve financial history; decide PII retention/anonymization, identity normalization (including case-insensitive email/phone), staff memberships, report recognition/denominator and privileged access. |
| D07 Provider and deployment | Confirm actual Chapa reference namespace/idempotency/verification/refund recovery, runtime pool/TLS and resource constraints, RPO/RTO. No live provider calls or deployment approval. |

Owner can approve architecture direction while keeping these choices as explicit implementation holds. A product-policy decision is not a license to expand V1; preserve existing safe behavior unless a reviewed correction is necessary.

## 9. Migration and next checkpoints

DB-02: qualify existing Laravel migrations and existing application, not the R04 schema as replacement. Start on exact independently approved develop baseline after CP integration reconciliation. Add isolated PostgreSQL 16 CI job; SQLite remains fast stabilization and regression baseline. Run clean migration, seeded upgrade fixture, actual constraint/index introspection, phone required/unique/null behavior, normalized email and case-sensitive LIKE/search behavior, JSON/enum/cast/decimal/timezone semantics, backup filename driver, session/pool behavior where applicable. Known reported failure in 2025_12_28_000002_make_hotels_phone_unique_and_required.php: HAVING select alias c on PostgreSQL (42703); reproduce before changing to aggregate expression HAVING COUNT(*) > 1, preserve duplicate report and reject inconsistent historical data. Do not claim T11 parity from SQLite. Pin original failures; distinguish engine incompatibilities from genuine existing defects. No blind migration rewrite, dependency upgrade or broad refactor.

DB-03: full logical model/data dictionary, all legacy table mapping (incl. guest counts, room numbers/types, price snapshots, timezones, zero amounts, media, audit, attendance, backup, settings), invariants and policy approvals. DB-04: physical DDL/migrations, privileges, indexes and query plans, transactional APIs and data backfill rehearsal. DB-05: separately authorized bounded implementation; expand before contract; preserve IDs and references; detect historical overlap/missing data, quarantine ambiguities, do not invent facts. Single write authority during cutover, pause affected writes if needed. No dual independent allocators, no destructive cleanup before separate approval. DB-06: independent application/DB/Neon qualification, actual role and recovery tests, migration from real-shape synthetic fixture, workload tests, fault injection, REST contract and frontend coordination. DB-07: migration/rollback rehearsal and separately authorized rollout; rollback cannot erase provider evidence or reenable unsafe writers.

Existing holds carried forward: CP03 Chapa-specific FI-01–FI-07/XI-02 and related online/financial regressions; CP04 B03/B08/B10/COM-02 and inclusive overlap semantics; CP05 real backup/restore/media R2/retention database enforcement; CP06 report semantics and frontend perPage:0 compatibility before combined rollout, T11 engine parity. Do not claim these application failures resolved by DB-00. Respect owner-directed frontend compatibility deferral and CP scope. Keep main stable, develop integration, focused branches and exact-head CI; independent review and owner authorization before merge/promotion. No production or live data.

## 10. DB-01 freeze gate and bounded independent review

Status: RC1 ready for review, not an independent verdict. Reviewer should compare CP-00, current CP snapshots and exact DB-00 qualification evidence. Check allocation/settlement FKs and null semantics, lock ordering and expiry boundary, financial recovery and provider observations, tenant/privilege separation, migration and policy ledger. Seek counterexamples in existing scope, not new product requirements. Distinguish prototype-proven, proposed, deferred and blocked. Return APPROVE / REQUEST_CHANGES with specific evidence, severity and necessary bounded remediation. Owner confirms architecture direction and unresolved policy holds before marking DB-01 frozen. DB-02 may be separately authorized as isolated compatibility qualification; no application integration or production rollout implied. No requirement to rerun DB-00 broad experiments merely for documentary review unless specific evidence is challenged.
