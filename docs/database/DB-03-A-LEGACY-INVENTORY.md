# DB03-A — Legacy source catalog and mapping register

Status: source inventory complete; detailed command-level and field-transform qualification continues in B–E. Baseline: `8f9a24ea3160edbf6597132fa93f80b490e49eb2`. Documentation only.

## Evidence boundary

All 38 migration up bodies and 17 application models inspected at the pinned baseline (12 migration bodies at kickoff, 26 this increment). All API route declarations and all eight factory/seeder files inspected. DB02-C recorded 207 column, 58 index and 65 constraint definitions identical on fresh/seeded PostgreSQL, not an independent DB03 catalog rerun. Post-merge run 52718642319: 659/3998, cached config 6/30, 38/38 migrations, 19 inherited failure records identical. The inventory below reconstructs source-level columns, including Laravel migration bookkeeping. It is not a query of an actual deployment. No database connection made. Any catalog discrepancy must be reconciled from retained catalog evidence or disposable replay in DB04 before physical migration; never infer missing column types or constraints.

## 1. Effective source column register

26 tables including framework migrations bookkeeping, 207 source-reconstructed columns. All listed columns are assigned to a destination domain; exact transform/nullability/default/provenance per target field is completed in B–E. Timestamps are historical labels until timezone evidence establishes instants.

| Source table | Effective columns (source reconstruction) | Destination / disposition |
|---|---|---|
| users | id, name, email, email_verified_at, password, role, active, created_at, updated_at, remember_token, hotel_id, phone_number, avatar_path, supervisor_id, google_subject | retain identity; normalize contacts; membership/credential rules B |
| password_reset_tokens | email, token, created_at | framework recovery; normalize lookup, revoke stale tokens, preserve security |
| sessions | id, user_id, ip_address, user_agent, payload, last_activity | framework session state; qualify Redis migration separately |
| cache | key, value, expiration | disposable cache; keep fallback until qualification |
| cache_locks | key, owner, expiration | framework cache locks, not booking authority |
| jobs | id, queue, payload, attempts, reserved_at, available_at, created_at | retain Laravel queue; not substitute for financial outbox |
| job_batches | id, name, total_jobs, pending_jobs, failed_jobs, failed_job_ids, options, cancelled_at, created_at, finished_at | framework queue state |
| failed_jobs | id, uuid, connection, queue, payload, exception, failed_at | framework failure evidence; redact and bound retention |
| personal_access_tokens | id, tokenable_type, tokenable_id, name, token, abilities, last_used_at, expires_at, created_at, updated_at | Sanctum credentials; existing compatibility, revocation; no raw tokens |
| hotels | id, name, phone, email, description, timezone, logo_path, created_at, updated_at, primary_admin_id, city, country | hotel aggregate; typed settings; retain IDs |
| audit_logs | id, timestamp, user_id, action, hotel_id, meta | append-only audit; safe actor reference; E |
| system_settings | id, key, value, created_at, updated_at | typed keys and stable settings; B |
| hotel_settings | id, hotel_id, key, value, created_at, updated_at | typed hotel policy; B |
| backups | id, type, hotel_id, status, size_bytes, path, created_by, created_at, updated_at | backup metadata; private object identity; E |
| rooms | id, hotel_id, type, price, capacity, description, created_at, updated_at, status | physical room + type/rate reference, separate readiness; B |
| reservations | id, room_id, user_id, check_in, check_out, status, guests, special_requests, created_at, updated_at, is_walk_in, guest_name, guest_email, guest_phone, total_amount, payment_status | canonical reservation/guest/quote/claim; C/D |
| notification_reads | id, user_id, audit_log_id, created_at, updated_at | per-user read receipt; E |
| hotel_images | id, hotel_id, image_url, alt_text, display_order, is_active, created_at, updated_at | hotel gallery metadata; B |
| room_images | id, room_id, image_url, alt_text, display_order, is_active, created_at, updated_at | room gallery metadata; B |
| attendance_records | id, user_id, hotel_id, date, status, note, created_at, updated_at | staff attendance with historical hotel; E |
| reservation_overrides | id, reservation_id, manager_id, new_status, note, created_at, updated_at | legacy history; named command audit; C/E |
| alerts | id, hotel_id, type, severity, message, status, created_at, updated_at | tenant alert lifecycle; E |
| reviews | id, hotel_id, user_id, rating, review, created_at, updated_at | reviews, unique hotel/user and completed-stay eligibility; E |
| payments | id, reservation_id, amount, currency, method, status, transaction_reference, collected_by, meta, created_at, updated_at, paid_at, reservation_intent_id | attempts/captures/refunds/observations/recovery; D |
| reservation_intents | id, user_id, hotel_id, room_type, check_in, check_out, nights, total_amount, currency, status, expires_at, created_at, updated_at | canonical reservation compatibility mapping; C/D |
| migrations | id, migration, batch | framework migration ledger; preserve |

Removed columns: hotels.address (city/country replacement); rooms.is_available (status migration, accessor remains); reservations.payment_method (payments.method replaces it). Do not invent dropped historical values. Historical migration bodies and down paths stay intact.

## 2. Migration coverage ledger (38/38)

| Sequence | Migration suffix or file | Effective change / caution |
|---:|---|---|
| 1 | 0001_01_01_000000_create_users_table | users, reset tokens, sessions |
| 2 | 0001_01_01_000001_create_cache_table | cache and cache_locks |
| 3 | 0001_01_01_000002_create_jobs_table | jobs, job_batches, failed_jobs |
| 4 | 2025_10_14_171149_create_personal_access_tokens_table | polymorphic credentials |
| 5 | 2025_10_21_193655_add_remember_token_to_users_table | nullable remember token |
| 6 | 2025_11_02_000100_create_hotels_table | hotels; nullable user hotel FK |
| 7 | 2025_11_02_000200_create_audit_logs_table | audit user cascade, hotel set null |
| 8 | 2025_11_02_000300_create_settings_tables | system/hotel settings JSON; no key uniqueness declared |
| 9 | 2025_11_02_000400_create_backups_table | backups; creator cascade |
| 10 | 2025_11_02_000500_create_rooms_and_reservations | room/hotel and reservation/room cascades; nullable customer |
| 11 | 2025_11_03_134531_add_phone_number_to_users_table | nullable phone |
| 12 | 2025_11_03_203407_add_primary_admin_id_to_hotels_table | nullable admin FK; first admin backfill not deterministic evidence of intent |
| 13 | 2025_11_09_121236_replace_address_with_city_and_country_in_hotels_table | address dropped, city/country added |
| 14 | 2025_11_09_150841_create_notifications_table | notification_reads; unique user/audit |
| 15 | 2025_12_10_000600_create_hotel_images_table | gallery |
| 16 | 2025_12_10_000700_create_room_images_table | gallery |
| 17 | 2025_12_11_000800_add_avatar_path_to_users_table | avatar |
| 18 | 2025_12_11_120000_add_supervisor_id_to_users_table | nullable self-FK |
| 19 | 2025_12_13_000900_create_attendance_records_table | staff attendance; indexes not uniqueness |
| 20 | 2025_12_13_001000_create_reservation_overrides_table | legacy override record |
| 21 | 2025_12_13_001100_create_alerts_table | tenant alerts |
| 22 | 2025_12_13_001200_add_manager_indexes_to_users_table | role/hotel/active indexes |
| 23 | 2025_12_18_111546_add_status_to_rooms_table | bool to status; historical occupancy uses planned checkout |
| 24 | 2025_12_18_111927_remove_is_available_from_rooms_table | remove bool |
| 25 | 2025_12_18_122237_add_is_walk_in_to_reservations_table | walk-in source flag |
| 26 | 2025_12_22_122937_add_payment_method_to_reservations_table | temporary method column |
| 27 | 2025_12_26_151332_create_reviews_table | unique hotel/user; rating comment not DB range proof |
| 28 | 2025_12_26_171056_create_payments_table | decimal capture-like rows, status/reference metadata |
| 29 | 2025_12_26_171144_update_reservations_for_payments | guest/quote/payment status, remove method |
| 30 | 2025_12_26_182355_add_paid_at_to_payments_table | nullable timestamp |
| 31 | 2025_12_26_185101_create_reservation_intents_table | 24h application intent, not claim |
| 32 | 2025_12_26_185101_update_payments_for_intents | nullable links, unique transaction reference |
| 33 | 2025_12_26_185101_update_reservations_payment_status_enum | unpaid/partial -> pending; overpaid -> paid; not proof of settlement |
| 34 | 2025_12_28_000001_add_unique_phone_number_to_users_table | unique phone |
| 35 | 2025_12_28_000002_make_hotels_phone_unique_and_required | fail-fast data check, PG NOT NULL and unique |
| 36 | 2025_12_28_000003_fix_users_phone_number_length_and_nullability | varchar20 NOT NULL intermediate, fail-fast |
| 37 | 2025_12_30_000001_make_users_phone_number_nullable_for_oauth | varchar20 nullable final |
| 38 | 2026_12_24_000001_add_google_subject_to_users_table | nullable unique provider subject |

## 3. Application entry-point inventory

Source: routes/api.php at baseline, all 17 app/Models classes. This is an entry-point/domain inventory, not a proof that every indirect writer is safe. B–E must trace concrete call sites including middleware, model hooks, factories, console commands, jobs and direct DB writes before implementation. No route retired merely because it appears legacy.

| Domain | Write entry points / helpers | Reads / compatibility surface |
|---|---|---|
| Identity | Auth Register/Login/Logout/PasswordReset/VerifyEmail/ResendVerification; Shared Profile (routed), other ProfileController (unrouted candidate); Admin User, SuperAdmin User and Hotel assignment; User hooks, CurrentWriteAuthority, AuthenticatedCredential | Profile, staff/user lists, manager employees/activities, OAuth callbacks, token/session authentication |
| Hotel/settings | SuperAdmin Hotel CRUD, Admin Settings, SuperAdmin Settings, HotelLogo; HotelSetting/SystemSetting setters, TimezoneService | public system settings, hotel lists/details, admin/superadmin settings, metrics |
| Rooms/media | Admin Room CRUD, Receptionist Room status, Admin HotelImage/RoomImage/HotelLogo, profile avatars, system logo, Media; reservation/manager override occupancy side effects | public and receptionist availability/calendar, catalog, admin/receptionist room views, occupancy |
| Booking | Customer ReservationIntent; Chapa fulfillment; Receptionist Reservation create/confirm/cancel/check-in/out; Manager Override; BookingInventory; admin/superadmin deletion guards | customer reservations, manager bookings/reports/calendar, public availability, dashboards |
| Financial | seven Chapa actions, webhook controller, customer payment verify/refund/status, walk-in collection, Reservation aggregate | admin payment lists/detail, customer status, reports, dashboard; provider contract frozen |
| Audit/notification | AuditLogger, notification markRead in admin/manager/superadmin; audit/resource projection | logs/detail, notifications, manager activities, retained login timestamps |
| Attendance/reviews | Manager Attendance store; Customer Review store | manager attendance, employee and reports; reviews/mine/public hotel |
| Alerts/metrics | Manager Alert read, MetricService and dashboards; seed/factory sources; no explicit alert write endpoint established in route inventory | alerts, dashboards/reports/occupancy |
| Backup | Admin Backup store; SuperAdmin Backup runFull/runHotel; BackupService | list/download and policy; no application restore route established |
| Framework | Sanctum, password broker, session/cache/queue/failed jobs, migrations | config, runtime, CI; not business authority |

Fixtures reviewed: HotelFactory, RoomFactory, UserFactory, ReservationFactory, DatabaseSeeder, SampleDataSeeder, SuperAdminSeeder, UserSeeder. SampleDataSeeder still supplies removed address field, omits city/country and creates confirmed reservation without explicit settlement; seed compatibility unqualified. SuperAdminSeeder embeds demo default credentials; never deploy that credential path publicly. RoomFactory sets capacity 1–6, sample rooms 2/4, while Admin Room create input capacity means number of rooms and persisted capacity starts at one; update writes same field with ambiguous comments. Do not infer guest capacity solely from writer intent. Fixture qualification belongs to DB05/06. Do not modify fixtures here.

## 4. Ambiguity / preservation ledger

| ID | Evidence | Required treatment |
|---|---|---|
| A01 | rooms has no room_number; receptionist serializes id as number | preserve ID, label as legacy identifier only; verified number or explicitly assigned synthetic demo number; no invented historical physical fact |
| A02 | capacity overloaded at API creation/update; guest counts sometimes forced to 1 | separate quantity from max guests; quarantine unknown capacity, keep original values |
| A03 | room type free text, variable prices | group only same-hotel known equivalent labels; retain original type and exact room price; no collapse of different pricing |
| A04 | status combines occupancy/serviceability/cleaning; historical status migration used checkout date | checked_in evidence authoritative including overdue; unknown readiness blocks check-in; no assumed clean |
| A05 | email case sensitivity, phone mixed normalization, OAuth subject, primary admin/supervisor cross-tenant links | collision/conflict report, no account merge, scoped membership and revocation |
| A06 | hotel timezone column vs hotel_settings timezone; admin defaults 15:00/11:00 vs D01 defaults | identify effective source/explicit value; preserve historical terms, no silent override; B |
| A07 | settings duplicates, JSON null vs missing, unused deposit/alternate gateway flags | explicit null/missing/false/zero mapping; preserve raw evidence, fail closed on conflicting authoritative keys |
| A08 | timestamps without timezone and no explicit actual checkout/check-in fields | never synthesize actual instants; provenance and nullable historical facts |
| A09 | intent/reservation linkage, zero/partial/overpaid legacy statuses, provider metadata | preserve facts; reconcile links, no capture/refund invention; C/D |
| A10 | destructive cascades, audit JSON credentials/PII, historical roles | restrictive relationships, safe protected evidence, anonymization; E |
| A11 | media paths versus URLs, shared objects, duplicate keys | retain references, verify object identity; no remote delete or transfer |
| A12 | historical regression and report semantics, seed incompatibility | keep known defects visible, baseline unchanged, version compatibility gates |

Source inventory stage is bounded: 38 migrations, 17 models, API declarations and eight fixture bodies covered; full per-controller indirect writer and test-case traceability not yet complete, deferred to domain increments B–E rather than falsely claiming exhaustive behavior proof. Physical catalog parity is inherited DB02 evidence, not re-executed in this stage.
