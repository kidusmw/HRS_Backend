# DB03 — Logical data model and legacy mapping

**Status:** Consolidated A–F logical candidate; C timing interpretation owner-approved; independent review pending; not frozen. **Date:** 2026-12-30.

## Baseline and boundaries

- Develop baseline: `8f9a24ea3160edbf6597132fa93f80b490e49eb2`.
- [Frozen DB01-RC4](https://github.com/kidusmw/HRS_Backend/blob/8f9a24ea3160edbf6597132fa93f80b490e49eb2/docs/database/DB-01-POSTGRESQL-ARCHITECTURE.md); [owner-authorized closure](https://github.com/kidusmw/HRS_Backend/pull/67#issuecomment-8216045344). The historical RC4 header is intentionally preserved; closure establishes freeze.
- DB02 PostgreSQL 16 compatibility integrated. Preserve migration history and historical qualification evidence; no SQLite active target.
- Demo only, synthetic data, test-mode Chapa, free-tier target. No application edits, SQL DDL, database access, provisioning, provider calls, destructive cleanup or deployment in DB03.
- DBI01–DBI10 and D01–D07 are controlling. Physical types, indexes, privileges, SQL triggers and rollout scripts belong to DB04 onward.

## A. Historical kickoff inventory (superseded by complete source register)

See [DB03-A legacy inventory](DB-03-A-LEGACY-INVENTORY.md) for 38/38 migration bodies, 17/17 models, 8/8 fixtures and route declarations; 26 source tables including migrations bookkeeping, 207 source-reconstructed columns, matching DB02's reported count. Detailed indirect-writer and field-transform traceability proceeds in B–E. See [DB03-B identity, tenant and catalog dictionary](DB-03-B-IDENTITY-TENANT-CATALOG.md) for the proposed logical contracts and ERD. See [DB03-C reservations and allocation](DB-03-C-RESERVATION-INVENTORY.md) and [DB03-D financial evidence and recovery](DB-03-D-FINANCIAL-RECOVERY.md) for the core dictionaries, lifecycle and qualification matrices. See [DB03-E reporting and supporting data](DB-03-E-REPORTING-SUPPORTING-DATA.md) and [DB03-F consolidation, crosswalk and qualification](DB-03-F-CONSOLIDATION.md). These are draft design documents, not implementation or independent acceptance.

The pinned Git tree contains 38 migration files. Twelve migration bodies inspected for initial mapping below; this is not the final effective catalog and does not substitute for full migration replay or application-writer inventory. Remaining migration bodies, all model relationships, routes, services and test evidence require mapping before DB03 completion.

| Source entity | Observed source fields/relationship | Proposed logical destination / unresolved mapping |
|---|---|---|
| users | ID, name, email unique, password, role, active, verification; nullable hotel FK added by hotels migration | Preserve IDs, separate stable actor and guest snapshot, normalize email with collision detection; verify later phone/OAuth/supervisor migrations |
| password_reset_tokens | email key, token, created_at | Preserve recovery security contract; no credential migration by inference, review revocation and TTL |
| sessions | session ID, nullable user_id, IP, agent, payload, last activity | Framework session state; Redis migration deferred until qualification, not business truth |
| hotels | ID, original address, timezone, contact, logo | Hotel aggregate, operating time policy; inspect subsequent location/contact/primary-admin changes |
| rooms | ID, hotel FK cascade, type string, decimal price, capacity, status added later | Physical room, normalized type, price/quote contract, housekeeping/serviceability distinct. Do not infer physical room number or capacity semantics |
| reservations | room FK cascade, nullable user, dates, state, guests, special requests; later walk-in flag, guest snapshot, total and payment status | Canonical reservation, preserve legacy IDs and historical dates; immutable quote and allocation; derive aggregate payment state, do not invent actual arrival/departure or price facts |
| reservation_intents | user/hotel, room type, dates, nights, quote, status, nullable expiry | Compatibility mapping to canonical reservation; correlate only with proven links; quarantine unmatched/ambiguous historical intents, do not synthesize active allocation |
| payments | amount decimal, currency, method, state, transaction ref, collector, metadata, nullable reservation and intent links after alteration | Separate attempt, verified capture, refund, observation and recovery evidence; preserve original IDs/reference mapping. A paid flag alone is not verified capture proof; no blind normalization of inconsistent links |
| system_settings / hotel_settings | key/value JSON, hotel FK for hotel settings | Preserve settings, explicitly define key uniqueness, typed operating policy, history/snapshot semantics |
| audit_logs | actor FK originally cascades on delete, nullable hotel, timestamp, action, JSON metadata | Immutable minimal audit record, no destructive actor cascade; preserve original evidence safely, avoid copying credentials/PII |

Source migrations read at baseline: `0001_01_01_000000_create_users_table.php`, `2025_11_02_000100_create_hotels_table.php`, `2025_11_02_000200_create_audit_logs_table.php`, `2025_11_02_000300_create_settings_tables.php`, `2025_11_02_000500_create_rooms_and_reservations.php`, `2025_12_18_111546_add_status_to_rooms_table.php`, `2025_12_18_122237_add_is_walk_in_to_reservations_table.php`, `2025_12_22_122937_add_payment_method_to_reservations_table.php`, `2025_12_26_171056_create_payments_table.php`, `2025_12_26_171144_update_reservations_for_payments.php`, `2025_12_26_185101_create_reservation_intents_table.php`, `2025_12_26_185101_update_payments_for_intents.php`.

Observed historical room-status migration uses planned checkout to infer occupancy; do not reproduce this inference for overdue checked-in guests. The legacy reservation payment_method column was subsequently dropped; payments.method is the observed source. Cascade clauses above describe source migration definitions, not a claim about every final effective constraint.

## B. Required follow-ups and planned increments

| Increment | Deliverable | Gate |
|---|---|---|
| DB03-A | Complete effective legacy catalog, writer/read/API/fixture inventory, mapping and ambiguity ledger | All 38 migrations accounted for; every legacy table/column classified; no data fabricated |
| DB03-B | Identity, tenant, catalog, settings, media, occupancy/housekeeping dictionary | Tenant ownership and identity collision policy; RC4-R02 corrected traceability |
| DB03-C | Booking, allocation, quote, dates, lifecycle dictionary and state transitions | RC4-R01 hold-start semantics, delayed commit/response proof plan; no late confirmation or early expiry |
| DB03-D | Attempts, captures, refund operations, external observations, financial recovery, inbox/outbox and idempotency | DB01-F01/F02 traceability; preserve unknown states, capacity and evidence; no provider assumption |
| DB03-E | Reports, audits, attendance, notifications, reviews, backup and framework data; privacy and migration mapping | CP06 booked-revenue semantics, no reprice; retain all V1 features, no silent retirement |
| DB03-F | Consolidated ERD, complete dictionary, invariant and acceptance-test ledger, migration/rollback mapping | Independent review and owner approval before DB04 |

## C. Mandatory review carry-forward

- RC4-R01 (Medium): owner approved the bounded post-commit activation interpretation on 2026-12-30 by proceeding following the explicit recommendation. Neon documents track_commit_timestamp unsupported. C specifies durable exclusive preparation followed by locked activation, immutable 15-minute deadline, bounded abandonment and no provider I/O before activation. Start is at/after observed allocation commit, not literal commit instant or response receipt; delayed response returns remaining time and never resets deadline. Physical/behavioral qualification remains mandatory.
- RC4-R02 (Low): correct traceability here: DBI10 structural cross-hotel FK evidence is limited to DB00 prototype; DB02 only qualified compatibility, not full tenant authorization/guest separation. DB03 defines logical constraints, DB04 physical constraints, DB05 implements commands and DB06 qualifies cross-tenant and guest isolation. No closure claim.
- DB01-F01: architecture closed; unresolved external refund observation counterexample remains a mandatory implementation gate. DB01-F02: architecture closed; blocked-deadline after capture lock regression remains mandatory. Carry 19 inherited regressions forward without suppression; CP checkpoint holds unchanged.

## D. Current disposition

A–F draft deliverables recorded. C timing interpretation approved; D specifies F01/F02 gates; E reporting/audit/retention dictionary and F consolidated ERD, source crosswalk, cutover/rollback, invariant ledger and review scope prepared. Full indirect call-site mapping, executable field transforms, exact lock graph and physical/behavioral qualification remain explicit downstream gates, subject to independent review of whether any ambiguity blocks DB04. RC4-R02 traceability correction recorded. No logical freeze or integration yet. Post-merge stabilization 52718642319 completed: 659/3998, cached config 6/30, migrations 38/38; mutation/style/routes passed, regression 19 failed/4 passed/73 assertions, all 19 failure records identical to RC4 after removing log timestamps. No DDL or code changes, new product policy, provider access, or independent approval.
