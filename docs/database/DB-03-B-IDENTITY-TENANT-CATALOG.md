# DB03-B — Identity, tenant and room catalog logical dictionary

**Disposition:** proposed logical model, documentation only; pending consolidated independent review. Baseline `8f9a24ea3160edbf6597132fa93f80b490e49eb2`; controlling frozen DB01-RC4 and [DB03-A inventory](DB-03-A-LEGACY-INVENTORY.md). No new product capability or physical schema authorization.

## 1. Conventions and authority

Stable BIGINT internal IDs; preserve existing IDs and references. Random opaque public references only where exposed by the future API, never authorization. Date is a hotel-local calendar label; instant is timezone-aware UTC; local time is a wall-clock label. Money is exact integer ETB minor units, not floating point. Required fields apply to new records; legacy unknown values require provenance and quarantine, never invented facts. The field dictionary specifies logical types, relationships, nullability and ownership; DB04 decides SQL representation, checks, constraints and indexes. Timestamps created/updated on mutable entities are instants for new rows; old timestamp conversion needs evidence of source timezone. No generic EAV for correctness-critical policy. Tenant scope derives from authenticated identity/current membership and resource ownership, not client-supplied hotel_id or public UUID.

## 2. Identity and access dictionary

| Entity | Field(s) | Logical contract |
|---|---|---|
| users | id, public_ref | required stable ID; opaque unique reference if externally exposed |
| users | name, email, email_key | name and original/display email; canonical trimmed case-insensitive email key unique across sign-in accounts; no alias stripping or provider-specific dot normalization |
| users | phone_e164 | nullable normalized globally unique non-null value per D06; distinguish missing from empty; do not infer country prefix from hotel |
| users | password_hash, remember_token | credential material restricted; nullable password only if explicitly non-password authentication supported; invalidate incompatible legacy sessions; no raw secrets in business evidence |
| users | google_subject | nullable unique trusted Google subject; stable identity independent of email; no auto-link by email |
| users | email_verified_at, active | nullable verified instant; active flag; cannot act without appropriate verified current authority; email change invalidates prior verification and credentials |
| users | role | required enum client/admin/manager/receptionist/superadmin; one role in V1, no new role engine |
| users | hotel_id, supervisor_id | nullable current membership links; staff authority requires valid hotel and correct role; unassigned staff cannot act on tenant; client and superadmin are not ordinary tenant staff; receptionist supervisor must be manager in same hotel; no cross-hotel hierarchy |
| users | avatar_object_ref | nullable media reference; public projection excludes credentials |
| users | retired_at, created_at, updated_at | retain stable historical actor identity; retired/deactivated cannot authenticate; no automatic hard-delete cascades |
| personal_access_tokens | existing framework fields | token hash, tokenable identity, abilities, use/expiry metadata; preserve existing Sanctum compatibility, bounded credential lifetime and revocation; scope comes from current user, not stale token alone |
| password_reset_tokens | existing email, token hash, created_at | email-keyed compatibility recovery; normalize lookup consistently, expire/revoke on account or email change; do not silently migrate live tokens to a new account |
| sessions | existing framework fields | session store, not business identity; qualify Redis separately; revocation must also invalidate session authority |

One user row/current hotel association is sufficient for the approved single-hotel staff policy; no multi-membership table required. Historical business events retain actor_id plus event-time hotel/role where relevant, never derive historical tenant from actor's current membership. Walk-in guest contact belongs to reservation snapshot (DB03-C), not an authentication identity. Existing isolated synthetic walk-in accounts retained as inactive legacy actors where referenced; link to snapshot only when provenance is established; never merge with a customer based on phone/email. Retire login capability without destroying referenced identity.

### Authority and lifecycle

| Principal | Scope | Logical commands |
|---|---|---|
| client | own account and own reservations; public catalog | profile/recovery, checkout, cancellation under policy, own reviews |
| receptionist | current assigned hotel | walk-in collection, authorized arrival/departure, room readiness, operational cancellation under policy |
| manager | current assigned hotel | named exception authorization, compatible room reassignment, no-show declaration, staff/attendance and read reports |
| admin | current assigned hotel | authorized staff/catalog/settings/media administration, scoped payment/audit/backup reads and existing permitted operations |
| superadmin | explicit platform operation | hotel/account administration, exceptional reconciliation, platform settings; every tenant-targeted operation must name and validate target |

The table is intended domain ownership, not a new permissions grant or a claim every command is currently routed. Existing CP02 permission/revocation constraints survive. Primary admin link is nullable for setup; when assigned it references an admin in that hotel (not one assigned elsewhere), no second primary hotel. Reassign/remove primary and supervisor links with account changes in a transaction; validate dependent staff; prevent implicit tenant transfer. No arbitrary role/status changes via generic profile mutation. Required authorizer and target identities lock/revalidate according to command-specific protocol; DB04 must reconcile authority locks with global room→reservation→capture→refund order and prove no reversed acquisition cycles. Historical audit actor and staff attribution are not mutable current scope.

### Identity migration

Preserve users.id, role, existing valid contact and verification facts; build collision register on trimmed case-insensitive email, normalized non-null phone and trusted provider subject. Reject invalid/missing required email for active login unless resolved; never guess contact or mark verified. Retain original display/evidence where necessary under D06 minimization; account email normalization must preserve ownership, not silently transfer verification or password recovery. Invalid phone may remain unknown only with authorized resolution and no required flow treating it as verified. Revoke stale credentials when identities/authority change. Orphan or inconsistent staff/hotel/supervisor/primary-admin records blocked from privileged access pending remediation. Synthetic demo seed credentials must be replaced with scoped environment-provided values before public deployment; no seed execution now.

## 3. Hotel and operating policy dictionary

| Entity | Field(s) | Logical contract |
|---|---|---|
| hotels | id, public_ref, name | stable ID, opaque public reference, required name |
| hotels | city, country, phone_e164, email, description | required existing city/country/unique phone contract, normalize phone only with proven source; nullable email/description; no invented address |
| hotels | timezone | required valid IANA name; authoritative operating zone for new bookings; resolve conflicting hotel_settings timezone before migration |
| hotels | primary_admin_id | nullable same-hotel admin; invariant above |
| hotels | logo_object_ref, retired_at, created_at, updated_at | nullable logo and retirement instant; referenced hotel retained; retirement blocks new sales and reconciles active stays |
| hotel operating policy | hotel_id | one current policy per hotel; source of truth for local operating settings |
| hotel operating policy | check_in_time, check_out_time | required local times; defaults 14:00 and 12:00 for new unconfigured hotels under D01; retain legitimate explicit configured values after validation |
| hotel operating policy | allow_online_booking, email_notifications | explicit booleans; default true as existing; false is not missing |
| hotel operating policy | cancellation_hours | V1 fixed 24-hour policy D04; retain legacy configurable values as history; incompatible setting must not silently alter approved cancellation rule |
| hotel operating policy | revision, updated_by, updated_at | stable revision/evidence for changes, audit; capture applicable timezone/times and terms on reservation (C); no retroactive rewrite |
| hotel_settings | id, hotel_id, key, value, timestamps | retain supported non-authoritative settings; unique hotel/key; validated key and typed JSON semantics, distinguish missing/null/false/zero; correctness-critical values owned by typed policy, no duplicate writer |
| system_settings | id, key, value, timestamps | unique key; system name, logo object reference and supported presentation settings; currency ETB, UTC event storage and test-only Chapa are policy, not mutable enabling switches |

Existing Admin Settings defaults 15:00/11:00, cancellation_hours 24, allow_online_booking/email_notifications true; future D01 defaults differ. Existing SuperAdmin settings writes timezone/logoUrl into hotel_settings while HotelController has hotels.timezone and logo_path. Preserve explicit valid settings; report duplicate/conflicting keys and value types, decide from verified configuration/history, not newest row alone. For historical reservations without known terms mark unknown; do not retrofit 14:00/12:00 or the newer cancellation rule as historical contractual facts. Resolve legacy effective defaults before migration and version external API compatibility. Deposit and SMS validation keys not proof of implemented product behavior; no deposit feature; Stripe/Telebirr flags may remain historical/read compatibility, not enabled gateways. DB03-C resolves DST gap/fold and precise scheduled-instant snapshots with D01/D04/D05; no arbitrary offset.

## 4. Room catalog and readiness dictionary

| Entity | Field(s) | Logical contract |
|---|---|---|
| room_types | id, hotel_id, code, display_name | required hotel-scoped identity; stable code unique per hotel; original free-text labels retained in legacy mapping |
| room_types | description, retired_at, created_at, updated_at | optional description/retirement; retirement prevents new sales; keep referenced type |
| rooms | id, hotel_id, public_ref, room_type_id | preserve existing physical row ID; type FK same hotel; one physical room per row, not aggregated quantity |
| rooms | room_number | required hotel-scoped unique nonempty label for new sellable rooms; separate from internal ID; historical unknown requires explicit verified or synthetic assignment before sale |
| rooms | max_guests | required positive integer for new sellable rooms; unknown legacy values quarantined from new sales until validated; booking guest count checked at claim creation and reassignment |
| rooms | description | nullable room-specific description |
| rooms | current_rate_minor, currency, rate_revision | positive exact ETB amount per night for new sale; revision records mutable current rate identity; quote snapshot separate, no historical recalculation; zero legacy rate retained as evidence, not sellable new zero-price stay |
| rooms | housekeeping | clean/dirty/cleaning; new room readiness explicitly established; unknown legacy housekeeping blocks check-in until confirmed |
| rooms | serviceability | operational/maintenance/unavailable; unknown legacy blocks sale and check-in; dated maintenance claims handled in C |
| rooms | retired_at, created_at, updated_at | no new allocation for retired room; preserve IDs/history and coordinate active claim resolution |
| physical occupancy | room_id, checked_in_reservation_id | derived from at most one checked-in stay, including overdue; no second mutable authority; actual arrival/departure in reservation (C) |
| dated allocation | room_id, date interval, exact owner | C owns allocation; not inferred from housekeeping/status; active claim exclusion authoritative |

Keep price per physical room to preserve existing room-specific pricing. No assumption every room of one type shares capacity or rate. Type normalization groups only proven equivalent labels per hotel, not across hotels; do not collapse distinct room records or merge prices. Rate revision is a logical version/snapshot reference, not a pricing engine. Bulk-create API quantity is separate from max_guests: Admin Room store currently accepts capacity as number of rows, sets each row capacity=1; update writes capacity with ambiguous comments; factories set 1–6, seeder 2/4. Preserve raw value, validate meaning with source evidence; do not automatically use it as guest limit for every migrated room. Receptionist transform currently uses id as number; use a labeled legacy identifier for display until physical label supplied, or explicit synthetic assignment for demo; keep API identifiers stable until versioned contract transition.

### Readiness and availability

| Condition | Sellability/readiness |
|---|---|
| Vacant, clean, operational | eligible for check-in only with valid confirmed booking and other guards |
| Occupied today, future interval unclaimed | future sale may be eligible, never physical second check-in |
| Dirty/cleaning, operational | no check-in; future sale may be eligible |
| Service restriction | exclude affected interval; current indefinite restriction blocks until resolved |
| Overdue checked-in stay | still occupied; alert and reconcile following booking; no auto eviction |
| Expired hold persisted | no confirmation; release under allocator lock before reuse |
| Unknown readiness/legacy room number or capacity | safe hold for affected operation, operator resolves; no fabricated availability |

A legacy status AVAILABLE is not proof of clean, OCCUPIED must be checked against actual checked_in record, MAINTENANCE conflates cleaning and repair, UNAVAILABLE does not establish reason or dated interval. Retain source state, use current occupancy evidence, quarantine contradictions and require authorized readiness confirmation. Do not release an overdue occupied room on scheduled checkout. Named readiness and maintenance commands audit changes; housekeeping alone cannot create/delete an allocation or change payment state. Retirement/closure with active booking needs D05 reconciliation, not a destructive cascade. Scope room ownership by hotel and composite FK contracts; no moving room across hotels in place.

## 5. Media dictionary

| Entity | Logical fields / contract |
|---|---|
| hotel_images | preserve id, hotel_id, object_ref, nullable alt_text, nonnegative display_order, is_active, timestamps; tenant-scoped |
| room_images | preserve id, room_id, hotel_id (structural matching), object_ref, nullable alt_text, nonnegative display_order, is_active, timestamps |
| media object reference | configured store/bucket and immutable opaque object key; legacy external URL separately classified; never treat arbitrary URL as owned object key |
| logo/avatar | nullable hotel, user or system object reference; reuse media adapter and existing upload limits; no new media service |

Use existing gallery rows, not new DAM or object inventory service. Retain current media identity/provenance, verify content and reference mapping before R2 migration. Do not delete shared or unknown objects; publish new references after staged upload, compensate DB failures, remove only safely unreferenced owned object after commit. Remote I/O outside correctness-critical DB locks when practical; CP05 compensation is not distributed atomicity. R2 qualification separate. No payment, audit or operational log data in media bucket. Backup bucket private and separate.

## 6. ERD — logical relationships

```mermaid
erDiagram
  HOTELS ||--o{ USERS : current_staff
  USERS o|--o{ USERS : supervises
  USERS o|--o| HOTELS : primary_admin
  HOTELS ||--|| HOTEL_OPERATING_POLICY : governs
  HOTELS ||--o{ HOTEL_SETTINGS : configures
  HOTELS ||--o{ ROOM_TYPES : classifies
  HOTELS ||--o{ ROOMS : owns
  ROOM_TYPES ||--o{ ROOMS : typed
  HOTELS ||--o{ HOTEL_IMAGES : displays
  ROOMS ||--o{ ROOM_IMAGES : displays
  USERS ||--o{ PERSONAL_ACCESS_TOKENS : authenticates
  USERS o|--o{ RESERVATIONS : customer_owner
  ROOMS ||--o{ RESERVATIONS : assigned
  ROOMS ||--o{ ROOM_ALLOCATIONS : claims
```

The staff association is optional on user side (clients, platform superadmin, unassigned staff); supervisor optional and same-hotel manager for receptionist. Primary-admin edges optional with same-hotel role constraint. Diagram does not grant permission; full reservation/claim/payment diagram C/D. A historical actor's role and membership can change without altering evidence.

## 7. Traceability and acceptance gates

| Control | Required qualification before implementation approval |
|---|---|
| DBI10 / RC4-R02 | DB00 structural cross-hotel FK evidence only; DB02 compatibility not tenant/guest qualification. Cross-hotel primary/supervisor/type/room/gallery/booking links rejected; read and write authorization with current roles, revoked credentials, forged public refs, concurrent reassignment; walk-in not linked by contact |
| D06 / DBI08 | case/whitespace and phone normalization collisions, nullable OAuth/phone, revoked recovery/session, immutable actor history after deactivation/transfer, anonymization without business-history loss |
| D01 / D05 / DBI01–02 | distinct quantity/capacity, per-room rates, hotel-local policy snapshots, overdue occupancy, dirty/unavailable/maintenance, retirement conflicts, same-hotel reassignment, no unsafe legacy status mapping |
| settings | missing/null/false/zero and conflicting duplicate values; typed policy one authority, audit and future-versus-historical defaults |
| media | shared references, unsafe external URL/path, DB failure compensation and scoped access; remote R2 separately qualified |
| migrations | preserve IDs and legacy evidence, explicit collisions and quarantine; no destructive cascade, no invented capacity/number/quote/instant; real-shaped synthetic seed and rollback rehearsal |

Source evidence inspected: migration inventory A; User/Hotel/Room/HotelSetting/SystemSetting/HotelImage/RoomImage and other model bodies; Admin Room/Settings/User, SuperAdmin Hotel/Settings/User, Auth Register/Login, Shared Profile and old ProfileController, Receptionist Room/Reservation, Manager Override, BookingInventory, CurrentWriteAuthority, Media, public Availability, settings requests and fixtures. Detailed all-writer/call-site and test-oracle mapping remains a subsequent implementation-traceability obligation; no physical validation claimed. RC4-R02 addressed in logical traceability, RC4-R01 deliberately open for C. No architecture reapproval sought; decisions above are proposed DB03 representation choices within frozen scope, subject to consolidated review.
