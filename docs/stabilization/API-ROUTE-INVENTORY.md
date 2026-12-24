# API route-to-test inventory

Source: routes/api.php at c38d61b82bd12c716a4dd9c740e122496aa0c582. 112 explicit route declarations enumerated; 112 have a candidate mapping from the existing test audit and reviewed tests; 0 are unmapped. This is a conservative manually assigned inventory, not measured coverage or evidence every mapping exercises all branches. Unmapped may include indirect or dynamic calls. Confirm each mapping against actual tests and runtime route list. HEAD aliases and framework-generated routes are not counted. Direct-action and concurrency tests supplement this inventory. No route is considered fully covered based on this table alone.

| Method | Route | Candidate test file(s) / gap |
|---|---|---|
| POST | `/api/register` | Feature/Auth/RegisterTest.php |
| POST | `/api/login` | Feature/Auth/LoginTest.php; RoleAccessTest.php |
| GET | `/api/auth/google/redirect` | Feature/Auth/GoogleRedirectTest.php (runtime pending) |
| GET | `/api/auth/google/callback` | Feature/Auth/GoogleAuthenticationTest.php; Regression/OAuthSecurityDefectsTest.php |
| GET | `/api/system/settings` | Feature/SuperAdmin/SettingsOperationsTest.php (runtime pending) |
| GET | `/api/email/verify/{id}/{hash}` | Feature/Auth/AccountRecoveryTest.php (runtime pending) |
| POST | `/api/password/forgot` | Feature/Auth/AccountRecoveryTest.php (runtime pending) |
| POST | `/api/password/reset` | Feature/Auth/AccountRecoveryTest.php (runtime pending) |
| GET | `/api/customer/hotels` | Feature/Customer/PublicHotelTest.php (runtime pending) |
| GET | `/api/customer/hotels/{id}` | Feature/Customer/PublicHotelTest.php (runtime pending) |
| GET | `/api/customer/hotels/{hotelId}/reviews` | Feature/Customer/HotelReviewTest.php (runtime pending) |
| GET | `/api/customer/hotels/{hotelId}/availability` | Feature/Customer/AvailabilityTest.php |
| GET | `/api/customer/hotels/{hotelId}/availability/checkin-dates` | Feature/Customer/AvailabilityCalendarTest.php (runtime pending) |
| GET | `/api/customer/hotels/{hotelId}/availability/checkout-dates` | Feature/Customer/AvailabilityCalendarTest.php (runtime pending) |
| POST | `/api/webhooks/chapa` | Feature/Payments/ChapaWebhookTest.php |
| GET | `/api/payments/chapa/verify` | Feature/Payments/PublicVerifyValidationTest.php; Regression/PublicVerifyDefectsTest.php (runtime pending) |
| POST | `/api/logout` | Feature/Auth/BearerProfileTest.php (runtime pending) |
| GET | `/api/profile` | Feature/Auth/BearerProfileTest.php (runtime pending) |
| PUT | `/api/profile` | Feature/Auth/BearerProfileTest.php (runtime pending) |
| PUT | `/api/profile/password` | Feature/Auth/ProfilePasswordTest.php |
| POST | `/api/customer/reservation-intents` | Feature/Customer/ReservationIntentTest.php |
| GET | `/api/customer/payments/status` | Feature/Payments/ChapaFulfillmentTest.php |
| POST | `/api/customer/payments/{paymentId}/refund` | Regression/KnownPaymentDefectsTest.php |
| GET | `/api/customer/reservations` | Feature/Customer/ReservationOwnershipTest.php |
| GET | `/api/customer/reviews/mine` | Feature/Customer/HotelReviewTest.php (runtime pending) |
| POST | `/api/customer/reviews` | Feature/Customer/HotelReviewTest.php (runtime pending) |
| POST | `/api/staff` | Feature/Auth/RoleAccessTest.php |
| GET | `/api/admin/dashboard/metrics` | Feature/Reports/RoleDashboardTest.php (runtime pending) |
| GET | `/api/admin/users` | Feature/Admin/StaffManagementTest.php (runtime pending) |
| POST | `/api/admin/users` | Feature/Admin/StaffManagementTest.php (runtime pending) |
| GET | `/api/admin/users/{id}` | Feature/Auth/RoleAccessTest.php (foreign tenant denial) |
| PUT | `/api/admin/users/{id}` | Feature/Auth/RoleAccessTest.php (foreign tenant denial) |
| DELETE | `/api/admin/users/{id}` | Feature/Auth/RoleAccessTest.php (foreign tenant denial) |
| GET | `/api/admin/rooms` | Feature/Admin/RoomManagementTest.php |
| POST | `/api/admin/rooms` | Feature/Admin/RoomManagementTest.php |
| GET | `/api/admin/rooms/{id}` | Feature/Admin/RoomManagementTest.php |
| PUT | `/api/admin/rooms/{id}` | Feature/Admin/RoomManagementTest.php |
| DELETE | `/api/admin/rooms/{id}` | Feature/Admin/RoomManagementTest.php |
| GET | `/api/admin/payments` | Feature/Admin/PaymentIsolationTest.php |
| GET | `/api/admin/payments/{id}` | Feature/Admin/PaymentIsolationTest.php |
| GET | `/api/admin/logs` | Feature/Admin/AuditLogIsolationTest.php (runtime pending) |
| GET | `/api/admin/logs/{id}` | Feature/Admin/AuditLogIsolationTest.php (runtime pending) |
| GET | `/api/admin/backups` | Feature/Admin/HotelBackupTest.php |
| POST | `/api/admin/backups` | Feature/Admin/HotelBackupTest.php |
| GET | `/api/admin/backups/{id}/download` | Feature/Admin/HotelBackupTest.php |
| GET | `/api/admin/hotel-images` | Feature/Admin/MediaManagementTest.php (runtime pending) |
| POST | `/api/admin/hotel-images` | Feature/Admin/MediaManagementTest.php (runtime pending) |
| PUT | `/api/admin/hotel-images/{id}` | Feature/Admin/MediaManagementTest.php (runtime pending) |
| DELETE | `/api/admin/hotel-images/{id}` | Feature/Admin/MediaManagementTest.php (runtime pending) |
| GET | `/api/admin/room-images` | Feature/Admin/MediaManagementTest.php (runtime pending) |
| POST | `/api/admin/room-images` | Feature/Admin/MediaManagementTest.php (runtime pending) |
| PUT | `/api/admin/room-images/{id}` | Feature/Admin/MediaManagementTest.php (runtime pending) |
| DELETE | `/api/admin/room-images/{id}` | Feature/Admin/MediaManagementTest.php (runtime pending) |
| GET | `/api/admin/settings` | Feature/Admin/HotelSettingsTest.php (runtime pending) |
| PUT | `/api/admin/settings` | Feature/Admin/HotelSettingsTest.php; Regression/ManagerAndSettingsDefectsTest.php (runtime pending) |
| GET | `/api/admin/hotel-logo` | Feature/Admin/MediaManagementTest.php (runtime pending) |
| POST | `/api/admin/hotel-logo` | Feature/Admin/MediaManagementTest.php (runtime pending) |
| GET | `/api/admin/notifications` | Feature/Admin/NotificationIsolationTest.php (runtime pending) |
| PATCH | `/api/admin/notifications/{id}/read` | Feature/Admin/NotificationIsolationTest.php (runtime pending) |
| GET | `/api/manager/dashboard` | Feature/Reports/RoleDashboardTest.php (runtime pending) |
| GET | `/api/manager/employees` | Feature/Manager/HotelOperationsTest.php (runtime pending) |
| GET | `/api/manager/attendance` | Feature/Manager/AttendanceAndOverrideTest.php (runtime pending) |
| POST | `/api/manager/attendance` | Feature/Manager/AttendanceAndOverrideTest.php (runtime pending) |
| GET | `/api/manager/overrides` | Feature/Manager/AttendanceAndOverrideTest.php (runtime pending) |
| POST | `/api/manager/overrides` | Feature/Manager/AttendanceAndOverrideTest.php; Regression/ManagerAndSettingsDefectsTest.php (runtime pending) |
| GET | `/api/manager/alerts` | Feature/Manager/AlertActivityTest.php (runtime pending) |
| GET | `/api/manager/bookings` | Feature/Manager/HotelOperationsTest.php (runtime pending) |
| GET | `/api/manager/reports` | Feature/Reports/HotelReportTest.php |
| GET | `/api/manager/occupancy` | Feature/Manager/HotelOperationsTest.php (runtime pending) |
| GET | `/api/manager/notifications` | Feature/Admin/NotificationIsolationTest.php (runtime pending) |
| PATCH | `/api/manager/notifications/{id}/read` | Feature/Admin/NotificationIsolationTest.php (runtime pending) |
| GET | `/api/manager/activities` | Feature/Manager/AlertActivityTest.php (runtime pending) |
| GET | `/api/receptionist/dashboard` | Feature/Reports/RoleDashboardTest.php (runtime pending) |
| GET | `/api/receptionist/rooms` | Feature/Receptionist/RoomOperationsTest.php (runtime pending) |
| GET | `/api/receptionist/rooms/available` | Feature/Receptionist/RoomOperationsTest.php (runtime pending) |
| PATCH | `/api/receptionist/rooms/{id}/status` | Feature/Receptionist/RoomOperationsTest.php (runtime pending) |
| GET | `/api/receptionist/availability/checkin-dates` | Feature/Customer/AvailabilityCalendarTest.php (runtime pending) |
| GET | `/api/receptionist/availability/checkout-dates` | Feature/Customer/AvailabilityCalendarTest.php (runtime pending) |
| GET | `/api/receptionist/reservations` | Feature/Receptionist/RoomOperationsTest.php (runtime pending) |
| POST | `/api/receptionist/reservations` | Feature/Receptionist/WalkInTest.php; Regression/KnownDataIntegrityDefectsTest.php; Concurrency/InventoryAndPaymentRaceTest.php |
| PATCH | `/api/receptionist/reservations/{id}/confirm` | Feature/Receptionist/ReservationLifecycleTest.php |
| PATCH | `/api/receptionist/reservations/{id}/cancel` | Feature/Receptionist/ReservationLifecycleTest.php |
| PATCH | `/api/receptionist/reservations/{id}/check-in` | Feature/Receptionist/ReservationLifecycleTest.php |
| PATCH | `/api/receptionist/reservations/{id}/check-out` | Feature/Receptionist/ReservationLifecycleTest.php |
| GET | `/api/receptionist/reports` | Feature/Reports/HotelReportTest.php |
| GET | `/api/super_admin/dashboard/metrics` | Feature/SuperAdmin/DashboardTest.php |
| GET | `/api/super_admin/users` | Feature/SuperAdmin/UserControllerTest.php |
| POST | `/api/super_admin/users` | Feature/SuperAdmin/UserControllerTest.php |
| GET | `/api/super_admin/users/{id}` | Feature/SuperAdmin/AdministrativeOperationsTest.php (runtime pending) |
| PUT | `/api/super_admin/users/{id}` | Feature/SuperAdmin/UserControllerTest.php |
| PATCH | `/api/super_admin/users/{id}/activate` | Feature/SuperAdmin/UserControllerTest.php |
| PATCH | `/api/super_admin/users/{id}/deactivate` | Feature/SuperAdmin/UserControllerTest.php |
| POST | `/api/super_admin/users/{id}/reset-password` | Feature/SuperAdmin/UserControllerTest.php |
| DELETE | `/api/super_admin/users/{id}` | Feature/SuperAdmin/AdministrativeOperationsTest.php (runtime pending) |
| GET | `/api/super_admin/hotels` | Feature/SuperAdmin/HotelControllerTest.php |
| POST | `/api/super_admin/hotels` | Feature/SuperAdmin/HotelControllerTest.php |
| GET | `/api/super_admin/hotels/{id}` | Feature/SuperAdmin/AdministrativeOperationsTest.php (runtime pending) |
| PUT | `/api/super_admin/hotels/{id}` | Feature/SuperAdmin/HotelControllerTest.php; Regression/KnownDataIntegrityDefectsTest.php (delete) |
| DELETE | `/api/super_admin/hotels/{id}` | Feature/SuperAdmin/HotelControllerTest.php; Regression/KnownDataIntegrityDefectsTest.php (delete) |
| GET | `/api/super_admin/logs` | Feature/SuperAdmin/AdministrativeOperationsTest.php (runtime pending) |
| GET | `/api/super_admin/logs/{id}` | Feature/SuperAdmin/AdministrativeOperationsTest.php (runtime pending) |
| POST | `/api/super_admin/backups/full` | Feature/SuperAdmin/BackupAuthorizationTest.php (denial) |
| POST | `/api/super_admin/backups/hotel/{hotelId}` | Feature/SuperAdmin/AdministrativeOperationsTest.php (runtime pending) |
| GET | `/api/super_admin/backups` | Feature/SuperAdmin/BackupAuthorizationTest.php (denial) |
| GET | `/api/super_admin/backups/{id}/download` | Feature/SuperAdmin/AdministrativeOperationsTest.php (runtime pending) |
| GET | `/api/super_admin/settings/system` | Feature/SuperAdmin/SettingsOperationsTest.php (runtime pending) |
| PUT | `/api/super_admin/settings/system` | Feature/SuperAdmin/SettingsOperationsTest.php (runtime pending) |
| POST | `/api/super_admin/settings/system` | Feature/SuperAdmin/SettingsOperationsTest.php (runtime pending) |
| GET | `/api/super_admin/settings/hotel/{hotelId}` | Feature/SuperAdmin/SettingsOperationsTest.php (runtime pending) |
| PUT | `/api/super_admin/settings/hotel/{hotelId}` | Feature/SuperAdmin/SettingsOperationsTest.php (runtime pending) |
| GET | `/api/super_admin/notifications` | Feature/SuperAdmin/AdministrativeOperationsTest.php (runtime pending) |
| PATCH | `/api/super_admin/notifications/{id}/read` | Feature/SuperAdmin/AdministrativeOperationsTest.php (runtime pending) |

Priority for unmapped routes: auth/email verification/password reset/logout, public payment verify and calendar, manager overrides and attendance, tenant-scoped settings/logs/images/notifications, customer reviews, and remaining role endpoints. Require positive and negative controls, persistence and tenant checks where applicable. Avoid real providers or production data.

Follow-up: seven additional mappings above are candidate tests pending runtime verification.

Run #7 verified previous auth/payment candidates. Nine new route mappings pending CI. Calendar tests avoid imposing a new adjacent-stay policy (B02 unresolved).

Run 51598498250 verified 165 baseline cases per database, 814 assertions, 13 ordinary regressions per engine, four race cases, logical restore and targeted mutation. Eleven new route mappings pending CI.

Run 51599923482 verified 183 baseline cases/901 assertions per engine, 13 regression failures per engine, four concurrency failures, restore and targeted mutation. Ten additional mappings pending CI.

Run 51600918781 verified 197 baseline cases/981 assertions per engine, 15 regression failures per engine, four concurrency failures, restore and targeted mutation. Fifteen additional mappings pending CI.

All declared routes now have candidate mappings; latest 16 await execution. This does not establish measured coverage, test adequacy or complete route-list verification. Earlier full backup mapping is denial only; real archive generation and recovery still outstanding.
