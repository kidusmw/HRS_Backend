# API route-to-test inventory

Source: routes/api.php at c38d61b82bd12c716a4dd9c740e122496aa0c582. 112 explicit route declarations enumerated; 112 have a candidate mapping from the existing test audit and reviewed tests; 0 are unmapped. This is a conservative manually assigned inventory, not measured coverage or evidence every mapping exercises all branches. Unmapped may include indirect or dynamic calls. Runtime method/URI list verified exactly in run 51613062622. Individual mapping adequacy remains for independent review. HEAD aliases and framework-generated routes are not counted. Direct-action and concurrency tests supplement this inventory. No route is considered fully covered based on this table alone.

| Method | Route | Candidate test file(s) / gap |
|---|---|---|
| POST | `/api/register` | Feature/Auth/RegisterTest.php |
| POST | `/api/login` | Feature/Auth/LoginTest.php; RoleAccessTest.php |
| GET | `/api/auth/google/redirect` | Feature/Auth/GoogleRedirectTest.php |
| GET | `/api/auth/google/callback` | Feature/Auth/GoogleAuthenticationTest.php; Regression/OAuthSecurityDefectsTest.php |
| GET | `/api/system/settings` | Feature/SuperAdmin/SettingsOperationsTest.php |
| GET | `/api/email/verify/{id}/{hash}` | Feature/Auth/AccountRecoveryTest.php |
| POST | `/api/password/forgot` | Feature/Auth/AccountRecoveryTest.php |
| POST | `/api/password/reset` | Feature/Auth/AccountRecoveryTest.php |
| GET | `/api/customer/hotels` | Feature/Customer/PublicHotelTest.php |
| GET | `/api/customer/hotels/{id}` | Feature/Customer/PublicHotelTest.php |
| GET | `/api/customer/hotels/{hotelId}/reviews` | Feature/Customer/HotelReviewTest.php |
| GET | `/api/customer/hotels/{hotelId}/availability` | Feature/Customer/AvailabilityTest.php |
| GET | `/api/customer/hotels/{hotelId}/availability/checkin-dates` | Feature/Customer/AvailabilityCalendarTest.php |
| GET | `/api/customer/hotels/{hotelId}/availability/checkout-dates` | Feature/Customer/AvailabilityCalendarTest.php |
| POST | `/api/webhooks/chapa` | Feature/Payments/ChapaWebhookTest.php (HTTP signature denial); Feature/Payments/ChapaFulfillmentTest.php (direct action positive) |
| GET | `/api/payments/chapa/verify` | Feature/Payments/PublicVerifyValidationTest.php; Feature/Payments/PaymentVerificationTest.php; Regression/PublicVerifyDefectsTest.php; Regression/VerificationReplayDefectsTest.php |
| POST | `/api/logout` | Feature/Auth/BearerProfileTest.php |
| GET | `/api/profile` | Feature/Auth/BearerProfileTest.php |
| PUT | `/api/profile` | Feature/Auth/BearerProfileTest.php |
| PUT | `/api/profile/password` | Feature/Auth/ProfilePasswordTest.php |
| POST | `/api/customer/reservation-intents` | Feature/Customer/ReservationIntentTest.php; Feature/Payments/CheckoutInitiationTest.php |
| GET | `/api/customer/payments/status` | Feature/Payments/ChapaFulfillmentTest.php |
| POST | `/api/customer/payments/{paymentId}/refund` | Feature/Payments/RefundOwnershipTest.php (B01 candidate HTTP positive/denial); Feature/Payments/RefundEligibilityTest.php (direct action positive); Regression/RefundOutcomeDefectsTest.php (T03) |
| GET | `/api/customer/reservations` | Feature/Customer/ReservationOwnershipTest.php |
| GET | `/api/customer/reviews/mine` | Feature/Customer/HotelReviewTest.php |
| POST | `/api/customer/reviews` | Feature/Customer/HotelReviewTest.php |
| POST | `/api/staff` | Feature/Auth/RoleAccessTest.php |
| GET | `/api/admin/dashboard/metrics` | Feature/Reports/RoleDashboardTest.php |
| GET | `/api/admin/users` | Feature/Admin/StaffManagementTest.php |
| POST | `/api/admin/users` | Feature/Admin/StaffManagementTest.php |
| GET | `/api/admin/users/{id}` | Feature/Admin/StaffManagementTest.php (HTTP positive); Feature/Auth/RoleAccessTest.php (foreign denial) |
| PUT | `/api/admin/users/{id}` | Feature/Auth/RoleAccessTest.php (HTTP foreign denial only) |
| DELETE | `/api/admin/users/{id}` | Feature/Auth/RoleAccessTest.php (HTTP foreign denial only) |
| GET | `/api/admin/rooms` | Feature/Admin/RoomManagementTest.php |
| POST | `/api/admin/rooms` | Feature/Admin/RoomManagementTest.php |
| GET | `/api/admin/rooms/{id}` | Feature/Admin/RoomManagementTest.php (HTTP foreign denial only) |
| PUT | `/api/admin/rooms/{id}` | Feature/Admin/RoomManagementTest.php (HTTP foreign denial only) |
| DELETE | `/api/admin/rooms/{id}` | Feature/Admin/RoomManagementTest.php (HTTP foreign denial and confirmed protection only); Regression/RoomHistoryDefectsTest.php (pending CI retention invariant) |
| GET | `/api/admin/payments` | Feature/Admin/PaymentIsolationTest.php |
| GET | `/api/admin/payments/{id}` | Feature/Admin/PaymentIsolationTest.php |
| GET | `/api/admin/logs` | Feature/Admin/AuditLogIsolationTest.php |
| GET | `/api/admin/logs/{id}` | Feature/Admin/AuditLogIsolationTest.php |
| GET | `/api/admin/backups` | Feature/Admin/HotelBackupTest.php |
| POST | `/api/admin/backups` | Feature/Admin/HotelBackupTest.php |
| GET | `/api/admin/backups/{id}/download` | Feature/Admin/HotelBackupTest.php |
| GET | `/api/admin/hotel-images` | Feature/Admin/MediaManagementTest.php |
| POST | `/api/admin/hotel-images` | Feature/Admin/MediaManagementTest.php |
| PUT | `/api/admin/hotel-images/{id}` | Feature/Admin/MediaManagementTest.php |
| DELETE | `/api/admin/hotel-images/{id}` | Feature/Admin/MediaManagementTest.php |
| GET | `/api/admin/room-images` | Feature/Admin/MediaManagementTest.php |
| POST | `/api/admin/room-images` | Feature/Admin/MediaManagementTest.php |
| PUT | `/api/admin/room-images/{id}` | Feature/Admin/MediaManagementTest.php |
| DELETE | `/api/admin/room-images/{id}` | Feature/Admin/MediaManagementTest.php |
| GET | `/api/admin/settings` | Feature/Admin/HotelSettingsTest.php |
| PUT | `/api/admin/settings` | Feature/Admin/HotelSettingsTest.php; Regression/ManagerAndSettingsDefectsTest.php |
| GET | `/api/admin/hotel-logo` | Feature/Admin/MediaManagementTest.php |
| POST | `/api/admin/hotel-logo` | Feature/Admin/MediaManagementTest.php |
| GET | `/api/admin/notifications` | Feature/Admin/NotificationIsolationTest.php |
| PATCH | `/api/admin/notifications/{id}/read` | Feature/Admin/NotificationIsolationTest.php |
| GET | `/api/manager/dashboard` | Feature/Reports/RoleDashboardTest.php |
| GET | `/api/manager/employees` | Feature/Manager/HotelOperationsTest.php |
| GET | `/api/manager/attendance` | Feature/Manager/AttendanceAndOverrideTest.php |
| POST | `/api/manager/attendance` | Feature/Manager/AttendanceAndOverrideTest.php |
| GET | `/api/manager/overrides` | Feature/Manager/AttendanceAndOverrideTest.php |
| POST | `/api/manager/overrides` | Feature/Manager/AttendanceAndOverrideTest.php; Regression/ManagerAndSettingsDefectsTest.php |
| GET | `/api/manager/alerts` | Feature/Manager/AlertActivityTest.php |
| GET | `/api/manager/bookings` | Feature/Manager/HotelOperationsTest.php |
| GET | `/api/manager/reports` | Feature/Reports/HotelReportTest.php |
| GET | `/api/manager/occupancy` | Feature/Manager/HotelOperationsTest.php |
| GET | `/api/manager/notifications` | Feature/Admin/NotificationIsolationTest.php |
| PATCH | `/api/manager/notifications/{id}/read` | Feature/Admin/NotificationIsolationTest.php |
| GET | `/api/manager/activities` | Feature/Manager/AlertActivityTest.php |
| GET | `/api/receptionist/dashboard` | Feature/Reports/RoleDashboardTest.php |
| GET | `/api/receptionist/rooms` | Feature/Receptionist/RoomOperationsTest.php |
| GET | `/api/receptionist/rooms/available` | Feature/Receptionist/RoomOperationsTest.php |
| PATCH | `/api/receptionist/rooms/{id}/status` | Feature/Receptionist/RoomOperationsTest.php |
| GET | `/api/receptionist/availability/checkin-dates` | Feature/Customer/AvailabilityCalendarTest.php |
| GET | `/api/receptionist/availability/checkout-dates` | Feature/Customer/AvailabilityCalendarTest.php |
| GET | `/api/receptionist/reservations` | Feature/Receptionist/RoomOperationsTest.php |
| POST | `/api/receptionist/reservations` | Feature/Receptionist/WalkInTest.php; Regression/KnownDataIntegrityDefectsTest.php; Regression/WalkInAccountIntegrityDefectsTest.php (pending CI); Concurrency/InventoryAndPaymentRaceTest.php |
| PATCH | `/api/receptionist/reservations/{id}/confirm` | Feature/Receptionist/ReservationLifecycleTest.php |
| PATCH | `/api/receptionist/reservations/{id}/cancel` | Feature/Receptionist/ReservationLifecycleTest.php |
| PATCH | `/api/receptionist/reservations/{id}/check-in` | Feature/Receptionist/ReservationLifecycleTest.php |
| PATCH | `/api/receptionist/reservations/{id}/check-out` | Feature/Receptionist/ReservationLifecycleTest.php |
| GET | `/api/receptionist/reports` | Feature/Reports/HotelReportTest.php |
| GET | `/api/super_admin/dashboard/metrics` | Feature/SuperAdmin/DashboardTest.php |
| GET | `/api/super_admin/users` | Feature/SuperAdmin/UserControllerTest.php |
| POST | `/api/super_admin/users` | Feature/SuperAdmin/UserControllerTest.php |
| GET | `/api/super_admin/users/{id}` | Feature/SuperAdmin/AdministrativeOperationsTest.php |
| PUT | `/api/super_admin/users/{id}` | Feature/SuperAdmin/UserControllerTest.php |
| PATCH | `/api/super_admin/users/{id}/activate` | Feature/SuperAdmin/UserControllerTest.php |
| PATCH | `/api/super_admin/users/{id}/deactivate` | Feature/SuperAdmin/UserControllerTest.php |
| POST | `/api/super_admin/users/{id}/reset-password` | Feature/SuperAdmin/UserControllerTest.php |
| DELETE | `/api/super_admin/users/{id}` | Feature/SuperAdmin/AdministrativeOperationsTest.php |
| GET | `/api/super_admin/hotels` | Feature/SuperAdmin/HotelControllerTest.php |
| POST | `/api/super_admin/hotels` | Feature/SuperAdmin/HotelControllerTest.php |
| GET | `/api/super_admin/hotels/{id}` | Feature/SuperAdmin/AdministrativeOperationsTest.php |
| PUT | `/api/super_admin/hotels/{id}` | Feature/SuperAdmin/HotelControllerTest.php |
| DELETE | `/api/super_admin/hotels/{id}` | Feature/SuperAdmin/HotelControllerTest.php; Regression/KnownDataIntegrityDefectsTest.php (delete) |
| GET | `/api/super_admin/logs` | Feature/SuperAdmin/AdministrativeOperationsTest.php |
| GET | `/api/super_admin/logs/{id}` | Feature/SuperAdmin/AdministrativeOperationsTest.php |
| POST | `/api/super_admin/backups/full` | Feature/SuperAdmin/BackupAuthorizationTest.php (HTTP denial only); Support/create-application-archive.php (service-level positive, not HTTP) |
| POST | `/api/super_admin/backups/hotel/{hotelId}` | Feature/SuperAdmin/AdministrativeOperationsTest.php |
| GET | `/api/super_admin/backups` | Feature/SuperAdmin/BackupAuthorizationTest.php (HTTP denial only) |
| GET | `/api/super_admin/backups/{id}/download` | Feature/SuperAdmin/AdministrativeOperationsTest.php |
| GET | `/api/super_admin/settings/system` | Feature/SuperAdmin/SettingsOperationsTest.php |
| PUT | `/api/super_admin/settings/system` | Feature/SuperAdmin/SettingsOperationsTest.php |
| POST | `/api/super_admin/settings/system` | Feature/SuperAdmin/SettingsOperationsTest.php |
| GET | `/api/super_admin/settings/hotel/{hotelId}` | Feature/SuperAdmin/SettingsOperationsTest.php |
| PUT | `/api/super_admin/settings/hotel/{hotelId}` | Feature/SuperAdmin/SettingsOperationsTest.php |
| GET | `/api/super_admin/notifications` | Feature/SuperAdmin/AdministrativeOperationsTest.php |
| PATCH | `/api/super_admin/notifications/{id}/read` | Feature/SuperAdmin/AdministrativeOperationsTest.php |


Final reconciliation: all mapped test files have executed in their respective suites; this is not proof each mapped route was positively exercised. Full backup and global backup list HTTP positive coverage remain gaps; archive rehearsal invokes actual service only. See [final handoff](CP01-REVIEW-HANDOFF.md).

F07: nine pairs lack demonstrated successful HTTP behavior: webhook, refund, staff PUT/DELETE, room GET/PUT/DELETE, global backup GET/full POST. Defect-triggering success is not an accepted positive oracle. Carry positives into relevant fix checkpoints. Prior 112/112 runtime match remains accepted, revised CI pending.
