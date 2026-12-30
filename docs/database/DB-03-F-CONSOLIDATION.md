# DB03-F — Consolidation, migration crosswalk and qualification handoff

**Status:** consolidated logical candidate, independent review pending. Baseline `8f9a24ea3160edbf6597132fa93f80b490e49eb2`. DB01-RC4 frozen via PR67; DB02 integrated. PR70 documentation only. This does not approve DDL, implementation, infrastructure or release.

## 1. Reading order and decision control

- [A: legacy source register](DB-03-A-LEGACY-INVENTORY.md): all 38 migrations, 17 models, eight fixture files and API route declarations accounted for; 26 tables including migrations bookkeeping, 207 source-reconstructed columns matching DB02 reported count.
- [B: identity, tenancy and catalog](DB-03-B-IDENTITY-TENANT-CATALOG.md)
- [C: reservations, inventory and timing](DB-03-C-RESERVATION-INVENTORY.md)
- [D: financial evidence and recovery](DB-03-D-FINANCIAL-RECOVERY.md)
- [E: reporting and supporting data](DB-03-E-REPORTING-SUPPORTING-DATA.md)
- [Frozen architecture](DB-01-POSTGRESQL-ARCHITECTURE.md) and [DB02 compatibility evidence](DB-02-COMPATIBILITY.md).

D01–D07 and DBI01–DBI10 control, with owner-approved RC4-R01 post-commit activation interpretation on 2026-12-30 recorded in C. Where an older draft sentence calls timing decision pending, C's explicit owner-approved interpretation supersedes it; qualification still open. No product feature expansion. Logical names are not mandated physical table names: DB04 may consolidate safe relationships without creating duplicate mutable authority. No physical database query or fresh test execution in DB03. The 207-column source reconstruction is not a live catalog export; DB04 reconcile retained evidence or disposable replay. A complete exhaustive direct/indirect call-site and executable field-transform migration plan is **not** established merely by this inventory; preserve explicit work in DB04/05 before cutover. Independent reviewer must assess whether remaining ambiguities block physical design.

## 2. Consolidated logical model

```mermaid
erDiagram
  HOTELS ||--o{ USERS : staff_scope
  USERS o|--o{ USERS : supervisor
  USERS o|--o| HOTELS : primary_admin
  HOTELS ||--|| HOTEL_OPERATING_POLICY : governs
  HOTELS ||--o{ ROOM_TYPES : classifies
  HOTELS ||--o{ ROOMS : owns
  ROOM_TYPES ||--o{ ROOMS : types
  HOTELS ||--o{ HOTEL_IMAGES : gallery
  ROOMS ||--o{ ROOM_IMAGES : gallery
  USERS ||--o{ PERSONAL_ACCESS_TOKENS : authenticates
  USERS o|--o{ RESERVATIONS : customer_owner
  HOTELS ||--o{ RESERVATIONS : scopes
  ROOMS ||--o{ RESERVATIONS : assigned
  RESERVATIONS ||--|| GUEST_SNAPSHOT : records
  RESERVATIONS ||--|| QUOTE : fixes
  QUOTE ||--|{ QUOTE_NIGHTS : allocates
  ROOMS ||--o{ ROOM_ALLOCATIONS : claims
  RESERVATIONS o|--o| ROOM_ALLOCATIONS : active_owner
  MAINTENANCE_BLOCKS o|--o| ROOM_ALLOCATIONS : active_owner
  RESERVATIONS ||--o{ ASSIGNMENT_HISTORY : records
  RESERVATIONS ||--o{ PAYMENT_ATTEMPTS : requests
  PAYMENT_ATTEMPTS ||--o{ PAYMENT_CAPTURES : evidence
  RESERVATIONS o|--o| PAYMENT_CAPTURES : accepts_one
  PAYMENT_CAPTURES ||--o{ REFUNDS : obligations
  PAYMENT_CAPTURES o|--o{ PROVIDER_REFUND_OBSERVATIONS : associated
  REFUNDS o|--o{ PROVIDER_REFUND_OBSERVATIONS : reconciled
  PAYMENT_CAPTURES o|--o{ FINANCIAL_RECOVERY : work
  REFUNDS o|--o{ FINANCIAL_RECOVERY : work
  WEBHOOK_INBOX ||--o{ FINANCIAL_RECOVERY : discovery
  RESERVATIONS ||--o{ TRANSACTIONAL_OUTBOX : events
  USERS o|--o{ AUDIT_EVENTS : attributed
  HOTELS o|--o{ AUDIT_EVENTS : scoped
  AUDIT_EVENTS ||--o{ NOTIFICATION_READS : receipt
  USERS ||--o{ NOTIFICATION_READS : reads
  USERS ||--o{ ATTENDANCE_RECORDS : recorded
  HOTELS ||--o{ ATTENDANCE_RECORDS : scoped
  HOTELS ||--o{ REVIEWS : receives
  USERS ||--o{ REVIEWS : writes
  HOTELS ||--o{ ALERTS : scoped
  HOTELS o|--o{ BACKUPS : scope
  USERS o|--o{ BACKUPS : requested
```

Supporting system/hotel settings, framework sessions/cache/queue/migration records, idempotency, protected evidence, reconciliation links and legacy identity map are specified in A–E. Diagram is not a physical DDL claim. Users may have no current hotel. Actor may be system/provider, not invented user 0. Active owner XOR and reciprocal exact claim FKs mandatory; accepted settlement reciprocal exact quote/tenant/currency, evidence independent of fulfillment. Unknown external association may live in protected evidence/recovery until known. Quote/snapshot cardinality mandatory for new records, historical missing evidence explicitly classified, not backfilled by guess. No second authority for occupancy, allocation or settlement.

## 3. Legacy migration crosswalk

Each row expands A's full column list into transformation families; all source columns remain accounted for. Source IDs and original evidence retained; historical unknowns not synthesized. Exact physical type and per-field SQL expressions, checksums and quarantine workflows belong to DB04 design/rehearsal. Preserve any field not explicitly transformed via source-compatible retention until mapping reviewed.

| Source | Target and transform | Migration gate |
|---|---|---|
| users | id retained; name/display email -> identity; normalized email/phone keys derived only on valid source; role/active/hotel/supervisor/verification/OAuth/credential/avatar/timestamps -> B | collision, verified ownership, scope and credential revocation; no silent merge |
| password_reset_tokens | retain broker compatibility or securely revoke old tokens at cutover | no recovery transfer across normalized collisions |
| sessions | framework-compatible state or explicit revocation/relogin | Redis separately qualified, no silent access continuity claim |
| cache | disposable framework cache | invalidate on cutover; no financial or inventory authority |
| cache_locks | framework cache lock state | drain safely; not booking locks |
| jobs | queue fields and pending identities retained | drain/reconcile in-flight work; no replay of unknown mutation |
| job_batches | framework batch metadata retained | pending/failed IDs accounted for |
| failed_jobs | failure evidence and identifiers retained with protected sensitive payload | redact/minimize with provenance; no blind replay |
| personal_access_tokens | framework token hash, abilities, expiry and tokenable linkage | validate ownership/revocation; not plaintext |
| hotels | id/name/location/contact/description/zone/admin/logo/timestamps -> B; retirement additive | verify unique normalized contact, IANA zone, scoped admin; no address fabrication |
| audit_logs | id/time/action/actor/hotel/meta -> immutable safe event plus restricted necessary evidence | event-time scope and time provenance; no current-role inference or credentials in projected metadata |
| system_settings | preserve id/key/value/timestamps; typed known keys, fixed ETB/UTC/test payment policy | duplicate key conflict; missing/null/false/zero distinct; preserve unknown keys without activating behavior |
| hotel_settings | preserve rows; typed operating policy is sole new authority | conflicting timezone/logo/defaults; don't reprice/rewrite old contract |
| backups | id/type/scope/status/size/path/actor/timestamps -> E metadata; legacy artifact identity verify separately | missing artifact not success proof; 7-day retention future |
| rooms | id/hotel/type/price/capacity/description/status/timestamps -> B physical room, type, exact current rate and independent readiness | number/capacity/type/status ambiguities; no invented clean, room or price |
| reservations | id/room/user/dates/status/guests/source/guest snapshot/total/payment status/notes/timestamps -> C canonical reservation, quote, guest and legacy state; actual events only on evidence | overlap, unknown settlement/occupancy/actual dates; no inferred active claim, no fabricated payment |
| notification_reads | user/audit/id/timestamps -> read receipt | duplicate/orphan scope check |
| hotel_images | gallery id/owner/path/alt/order/active/timestamps -> media refs | verify ownership/object identity; no arbitrary remote delete |
| room_images | same plus room-derived verified hotel -> B | structural tenant check |
| attendance_records | id/user/hotel/date/status/note/timestamps -> E daily record/history | duplicate/ambiguous provenance retained; no inferred absence |
| reservation_overrides | retain historical row, status/note/manager/time | no replay as commands, no terminal reopening |
| alerts | id/hotel/type/severity/message/status/timestamps -> E | valid enum/scope; no automatic settlement resolution |
| reviews | id/hotel/user/rating/text/timestamps -> E | validate uniqueness and scope; old eligibility unknown if unproven |
| payments | all 13 fields retained as evidence/source mapping; exact decimal minor-unit conversion; verified attempts/captures/refund/observation only on proof | unsupported method/currency, reference ambiguity, unknown/refund metadata; preserve original links and paid_at provenance |
| reservation_intents | preserve id/customer/hotel/type/dates/nights/total/currency/status/deadline/timestamps -> compatibility/source map | link only with proven evidence; pending intent not a new exclusive hold |
| migrations | retain id/migration/batch | no rewrite/reset; additive migrations |

Removed source columns are historical migration evidence, not live fields: hotels.address, rooms.is_available, reservations.payment_method. No copying guessed replacements. All new public refs generated independently of PII and not authorization; source numeric IDs preserved. Exact mapping for a source row can be retain / transform / quarantine / explicitly retire only after owner-approved destructive cleanup. No routine delete of financial/history rows.

## 4. Coordinated cutover and rollback design

1. Inventory and read-only preflight of disposable real-shaped synthetic data, schema/constraints, data quality, duplicates, inconsistent scope and links, missing facts, invalid dates/money and overlap. Record counts and reason-coded quarantine; never correct ambiguity automatically. No production data.
2. Additive expand schema, independent migration role, restricted runtime role, explicit extension and TLS/profile prerequisites. Use direct connection for migrations/backups. Keep old writer until controlled switch; new shadow data is not second authority.
3. Backfill stable mappings and historical evidence; repeatable/idempotent by source IDs; verify source totals/counts and per-scope invariant checks, checksum and unambiguous links. Isolate ambiguous rows so they cannot enter new allocation/settlement. Stop cutover for unresolved active occupancy or financial risk, do not simply hide it.
4. Drain or pause affected writes, reconcile in-flight/unknown provider operations; retain callback/inbox evidence; perform final delta and switch all relevant writers atomically/under reviewed maintenance gate. No overlapping legacy inclusive and new half-open allocator. Session/token and frontend version compatibility qualified; no real provider calls.
5. Verify single authority, scope, exact quotes, historical preservation, recovery and API compatibility. Dry-run restore and forward correction on isolated data; hold irreversible cleanup for separate authorization. Monitor backlog, conflict and quota; no paid commitment.
6. Rollback must preserve all new committed financial facts and bookings; do not restore over post-cutover operations or reopen unsafe legacy writer. Prefer bounded forward correction or pause writes and reconcile; only revert routing/schema if proven compatible and lossless. Seven-day pre-migration backup is recovery input, not permission to discard post-cutover data.

## 5. Invariants and evidence ledger

| Invariant | Logical owner | Required qualification (not passed here) |
|---|---|---|
| DBI01 exclusion and ownership | C, allocator and claim | DB04 constraints + DB05 all-writer protocol + DB06 concurrent online/walk-in/maintenance, adjacent vs overlap, reciprocal FK null bypass |
| DBI02 physical occupancy | B/C | checked-in unique, overdue, dirty/service restriction, early checkout/reassignment/extension, no auto eviction |
| DBI03 state and expiry | C | RC4-R01 approved interpretation: prepare/activate, commit/response delay, abandonment, lost response, no extension; F02 lock wait; terminal reopen denied |
| DBI04 immutable exact settlement | C/D | immutable quote/nights/dates/deadline/accepted capture; exact currency/amount/tenant/reference, positive new quote, late/duplicate denial |
| DBI05 independent capture | D | durable capture before fulfillment failure, unmatched/late/duplicate evidence, recovery discovery |
| DBI06 refund capacity | D | F01 1000+1000 counterexample; unresolved observation blocks reserve/dispatch, matched once, unknown/in-flight retained, concurrency and crash/lease provider spy |
| DBI07 active booking/refund | C/D | active accepted full refund denied, independent duplicate recovery, external evidence retained and check-in blocked, cancellation/audit/refund atomic |
| DBI08 history | B/E | restrictive history FK, retirement, D06 dual deadline, restored anonymization, no cascade/reprice/fabricated facts |
| DBI09 idempotency and audit | D/E | same/different hash, inbox replay, outbox fencing, transaction audit rollback, no blind network retry |
| DBI10 tenant and guest separation | B–E | RC4-R02 corrected: DB00 limited structural probe; DB02 compatibility not authorization proof; current scope/revocation and cross-tenant command/query plus guest snapshots DB05/06 |

D01 dates/time/1–30/365 and D02 hold timing C; D03 exact ETB/walk-in D; D04 cancellation/financial recovery C/D; D05 operations B/C; D06 identity/minimization/history B/E; D07 demo provider/host/recovery D/E. D02 original literal commit timestamp cannot be assumed on Neon; owner accepts post-commit interpretation, physical timing verification remains mandatory. Confirmation decision linearization and DST gap/fold interpretation require explicit DB04 review (no silent late acceptance). F01/F02 are architecture-closed, not prototype defects closed. RC4-R02 logical trace corrected; full tenant isolation not claimed. DB02 qualification evidence and original CP03/04 holds retained; CP05 physical backup/media/retention and CP06 month overflow/invalid dates/T11/perPage compatibility remain separate. Known 19 inherited failures at baseline not suppressed.

## 6. Writer and API traceability gates

A enumerates route/controller domains. C/D source inspection confirms current intent does not allocate; webhook and verification/refund actions take payment-first locks in places; receptionist/manager write reservation and room state separately from online fulfillment, and manager override accepts target status. All must route through shared allocator and financial protocol; not safe to reuse legacy lock order. B found current role/primary/supervisor/media/settings side effects; E found attendance GET mutation, current-role-dependent historical reports and response-only audit filtering. No hidden mutation allowed outside reviewed authority. Full exact call graph of all controllers, model hooks, direct DB updates, middleware, console/jobs, fixture writers, test-oracle mapping and route-by-route request/response parity **still requires completion** before implementation; no claim all call sites audited. DB04 must bind the physical lock order including identity/policy/room rows and proof of absence of reversal, statement-level constraints and queries; DB05 must map each legacy write entry point and prove removal/adapter transition before activation. Frontend migration remains separately coordinated.

## 7. Independent review handoff

Review exact PR70 head and merge tree against frozen DB01 and integrated DB02; compare A source register to actual migrations/models, verify source count reconciliation, dictionary cardinalities and scopes, all crosswalk dispositions, C owner-approved timing and boundary limitations, D capacity/recovery and provider uncertainty, E reporting denominators/event provenance and retention, rollback single authority. Focus on blockers to physical design; distinguish logical sufficiency from missing executable migration/call-site/qualification evidence. Explicitly assess unresolved DST, confirmation linearization, attendance compatibility, unknown historical metric denominator and legacy preparation timeout; request bounded fixes if these make physical design ambiguous. No broad prototype rerun unless evidence disputed; no real payment or cloud credentials, no code/DDL/provisioning/merge. Return APPROVE / APPROVE_WITH_CONDITIONS / REQUEST_CHANGES with severity, precise source and necessary next gate. Owner approval and exact CI/merge verification before freeze/integration, then DB04. No main promotion.
