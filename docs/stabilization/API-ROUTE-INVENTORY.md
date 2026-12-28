# API route-to-test inventory

Source: routes/api.php at c38d61b82bd12c716a4dd9c740e122496aa0c582. 113 explicit route declarations enumerated (112 historical + one IR02 recovery route); 113 have a candidate mapping from the existing test audit and reviewed tests; 0 are unmapped. This is a conservative manually assigned inventory, not measured coverage or evidence every mapping exercises all branches. Unmapped may include indirect or dynamic calls. Runtime method/URI list verified exactly in run 51613062622. Individual mapping adequacy remains for independent review. HEAD aliases and framework-generated routes are not counted. Direct-action and concurrency tests supplement this inventory. No route is considered fully covered based on this table alone.

| Method | Route | Candidate test file(s) / gap |
|---|---|---|
| POST | `/api/register` | Feature/Auth/RegisterTest.php; Feature/Auth/AccountVerificationBoundaryTest.php |
| POST | `/api/login` | Feature/Auth/LoginTest.php; Feature/Auth/RoleAccessTest.php; Feature/Auth/AccountVerificationBoundaryTest.php; Concurrency/CredentialRaceTest.php |
| GET | `/api/auth/google/redirect` | Feature/Auth/GoogleRedirectTest.php |
| GET | `/api/auth/google/callback` | Feature/Auth/GoogleAuthenticationTest.php (promoted OAuth regressions and same-browser replay) |
| GET | `/api/system/settings` | Feature/SuperAdmin/SettingsOperationsTest.php |
| GET | `/api/email/verify/{id}/{hash}` | Feature/Auth/AccountRecoveryTest.php; Feature/Auth/CredentialLifecycleTest.php; Feature/Auth/CP02IR03RecoveryBoundaryTest.php |
| POST | `/api/email/verification-notification` | Feature/Auth/CP02IR02SecurityTest.php; Feature/Auth/VerificationResendTest.php (IR02 HTTP positive, denial, throttle and delivery recovery); Feature/Auth/CP02IR03RecoveryBoundaryTest.php |
| POST | `/api/password/forgot` | Feature/Auth/AccountRecoveryTest.php; Feature/SuperAdmin/RecoveryDeliveryTest.php; Feature/Auth/CP02IR03RecoveryBoundaryTest.php |
| POST | `/api/password/reset` | Feature/Auth/AccountRecoveryTest.php; Feature/Auth/CredentialLifecycleTest.php; Feature/SuperAdmin/RecoveryDeliveryTest.php; Concurrency/CredentialRaceTest.php; Feature/Auth/CP02IR03RecoveryBoundaryTest.php |
| GET | `/api/customer/hotels` | Feature/Customer/PublicHotelTest.php |
| GET | `/api/customer/hotels/{id}` | Feature/Customer/PublicHotelTest.php |
| GET | `/api/customer/hotels/{hotelId}/reviews` | Feature/Customer/HotelReviewTest.php |
| GET | `/api/customer/hotels/{hotelId}/availability` | Feature/Customer/AvailabilityTest.php; Feature/Receptionist/CP04AvailabilityOccupancyTest.php |
| GET | `/api/customer/hotels/{hotelId}/availability/checkin-dates` | Feature/Customer/AvailabilityCalendarTest.php |
| GET | `/api/customer/hotels/{hotelId}/availability/checkout-dates` | Feature/Customer/AvailabilityCalendarTest.php |
| POST | `/api/webhooks/chapa` | Feature/Payments/ChapaWebhookTest.php (HTTP signature denial); Feature/Payments/ChapaFulfillmentTest.php (direct action positive); Feature/Payments/CP03WebhookSettlementTest.php; Feature/Payments/CP03CaptureRecoveryTest.php; Feature/Payments/CP03LateCaptureExpiryTest.php |
| GET | `/api/payments/chapa/verify` | Feature/Payments/PublicVerifyValidationTest.php; Feature/Payments/PaymentVerificationTest.php; Feature/Payments/PublicVerifyIntegrityTest.php; Feature/Payments/VerificationReplayIntegrityTest.php; Feature/Payments/CP03SettlementTest.php |
| POST | `/api/logout` | Feature/Auth/BearerProfileTest.php; Feature/Auth/LogoutContractTest.php; Feature/Auth/AccountVerificationBoundaryTest.php |
| GET | `/api/profile` | Feature/Auth/BearerProfileTest.php |
| PUT | `/api/profile` | Feature/Auth/BearerProfileTest.php; Feature/Auth/CredentialLifecycleTest.php; Feature/Admin/CP05IR01MediaTest.php |
| PUT | `/api/profile/password` | Feature/Auth/ProfilePasswordTest.php |
| POST | `/api/customer/reservation-intents` | Feature/Customer/ReservationIntentTest.php; Feature/Payments/CheckoutInitiationTest.php; Feature/Payments/CP03CheckoutIntegrityTest.php |
| GET | `/api/customer/payments/status` | Feature/Payments/ChapaFulfillmentTest.php |
| POST | `/api/customer/payments/{paymentId}/refund` | Feature/Payments/RefundOwnershipTest.php (B01 candidate HTTP positive/denial); Feature/Payments/RefundEligibilityTest.php (direct action positive); Feature/Payments/RefundOutcomeIntegrityTest.php (T03); Feature/Payments/CP03RefundIntegrityTest.php |
| GET | `/api/customer/reservations` | Feature/Customer/ReservationOwnershipTest.php |
| GET | `/api/customer/reviews/mine` | Feature/Customer/HotelReviewTest.php |
| POST | `/api/customer/reviews` | Feature/Customer/HotelReviewTest.php |
| POST | `/api/staff` | Feature/Auth/RoleAccessTest.php |
| GET | `/api/admin/dashboard/metrics` | Feature/Reports/RoleDashboardTest.php |
| GET | `/api/admin/users` | Feature/Admin/StaffManagementTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php |
| POST | `/api/admin/users` | Feature/Admin/StaffManagementTest.php; Feature/Admin/CP02IR03WriteAuthorizationTest.php; Feature/Admin/CP02IR03WriteBoundaryTest.php |
| GET | `/api/admin/users/{id}` | Feature/Admin/StaffManagementTest.php (HTTP positive); Feature/Auth/RoleAccessTest.php (foreign denial); Feature/Manager/CP02IR03TenantIsolationTest.php |
| PUT | `/api/admin/users/{id}` | Feature/Auth/RoleAccessTest.php (foreign denial); Feature/Auth/CredentialLifecycleTest.php (HTTP positive, revocation and rollback); Feature/Admin/CP02IR03WriteAuthorizationTest.php; Feature/Admin/CP02IR03WriteBoundaryTest.php |
| DELETE | `/api/admin/users/{id}` | Feature/Auth/RoleAccessTest.php (foreign denial); Feature/Auth/CredentialLifecycleTest.php (HTTP positive and recovery reassignment); Feature/Admin/CP02IR03WriteAuthorizationTest.php; Feature/Admin/CP02IR03WriteBoundaryTest.php; Feature/Payments/CP03IR01AccountOwnershipTest.php |
| GET | `/api/admin/rooms` | Feature/Admin/RoomManagementTest.php |
| POST | `/api/admin/rooms` | Feature/Admin/RoomManagementTest.php |
| GET | `/api/admin/rooms/{id}` | Feature/Admin/RoomManagementTest.php (HTTP foreign denial only) |
| PUT | `/api/admin/rooms/{id}` | Feature/Admin/RoomManagementTest.php (foreign denial); Feature/Receptionist/CP04CrossWriterOccupancyTest.php (occupancy denial and price-only control) |
| DELETE | `/api/admin/rooms/{id}` | Feature/Admin/RoomManagementTest.php (HTTP foreign denial and confirmed protection only); Feature/SuperAdmin/RoomHistoryDefectsTest.php (pending CI retention invariant); Feature/SuperAdmin/RoomHistoryDefectsTest.php; Feature/SuperAdmin/CP05RetentionTest.php; Feature/SuperAdmin/CP05IR01DeletionTest.php |
| GET | `/api/admin/payments` | Feature/Admin/PaymentIsolationTest.php |
| GET | `/api/admin/payments/{id}` | Feature/Admin/PaymentIsolationTest.php |
| GET | `/api/admin/logs` | Feature/Admin/AuditLogIsolationTest.php; Feature/Admin/CP02IR03AuditAuthorizationTest.php; Feature/Admin/CP02IR04TenantBoundaryTest.php |
| GET | `/api/admin/logs/{id}` | Feature/Admin/AuditLogIsolationTest.php; Feature/Admin/CP02IR03AuditAuthorizationTest.php; Feature/Admin/CP02IR04TenantBoundaryTest.php |
| GET | `/api/admin/backups` | Feature/Admin/HotelBackupTest.php |
| POST | `/api/admin/backups` | Feature/Admin/HotelBackupTest.php; Feature/Admin/CP05IR01ExportTest.php |
| GET | `/api/admin/backups/{id}/download` | Feature/Admin/HotelBackupTest.php; Feature/Admin/CP05IR01ExportTest.php |
| GET | `/api/admin/hotel-images` | Feature/Admin/MediaManagementTest.php |
| POST | `/api/admin/hotel-images` | Feature/Admin/MediaManagementTest.php; Feature/Admin/CP05MediaSafetyTest.php; Feature/Admin/MediaIntegrityDefectsTest.php; Feature/Admin/CP05IR01MediaTest.php |
| PUT | `/api/admin/hotel-images/{id}` | Feature/Admin/MediaManagementTest.php |
| DELETE | `/api/admin/hotel-images/{id}` | Feature/Admin/MediaManagementTest.php; Feature/Admin/CP05MediaSafetyTest.php |
| GET | `/api/admin/room-images` | Feature/Admin/MediaManagementTest.php |
| POST | `/api/admin/room-images` | Feature/Admin/MediaManagementTest.php; Feature/Admin/CP05MediaSafetyTest.php; Feature/Admin/MediaIntegrityDefectsTest.php; Feature/Admin/CP05IR01MediaTest.php |
| PUT | `/api/admin/room-images/{id}` | Feature/Admin/MediaManagementTest.php |
| DELETE | `/api/admin/room-images/{id}` | Feature/Admin/MediaManagementTest.php; Feature/Admin/CP05MediaSafetyTest.php |
| GET | `/api/admin/settings` | Feature/Admin/HotelSettingsTest.php |
| PUT | `/api/admin/settings` | Feature/Admin/HotelSettingsTest.php; Feature/Admin/ManagerAndSettingsDefectsTest.php; Feature/Admin/CP05SettingsTest.php; Feature/Admin/CP05MediaSafetyTest.php; Feature/Admin/CP05IR01SettingsAuditTest.php |
| GET | `/api/admin/hotel-logo` | Feature/Admin/MediaManagementTest.php |
| POST | `/api/admin/hotel-logo` | Feature/Admin/MediaManagementTest.php; Feature/Admin/CP05MediaSafetyTest.php |
| GET | `/api/admin/notifications` | Feature/Admin/NotificationIsolationTest.php; Feature/Admin/CP02IR04TenantBoundaryTest.php |
| PATCH | `/api/admin/notifications/{id}/read` | Feature/Admin/NotificationIsolationTest.php; Feature/Admin/CP02IR04TenantBoundaryTest.php |
| GET | `/api/manager/dashboard` | Feature/Reports/RoleDashboardTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php |
| GET | `/api/manager/employees` | Feature/Manager/HotelOperationsTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php |
| GET | `/api/manager/attendance` | Feature/Manager/AttendanceAndOverrideTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php |
| POST | `/api/manager/attendance` | Feature/Manager/AttendanceAndOverrideTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php |
| GET | `/api/manager/overrides` | Feature/Manager/AttendanceAndOverrideTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php; Feature/Admin/CP02IR04TenantBoundaryTest.php |
| POST | `/api/manager/overrides` | Feature/Manager/AttendanceAndOverrideTest.php; Feature/Manager/CP04OverrideRollbackTest.php; Feature/Receptionist/CP04BookingAtomicityTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php; Feature/Receptionist/CP04InventorySafetyTest.php; Feature/Receptionist/CP04CrossWriterOccupancyTest.php; Feature/Manager/CP04OverrideOccupancyRollbackTest.php |
| GET | `/api/manager/alerts` | Feature/Manager/AlertActivityTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php |
| GET | `/api/manager/bookings` | Feature/Manager/HotelOperationsTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php |
| GET | `/api/manager/reports` | Feature/Reports/HotelReportTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php |
| GET | `/api/manager/occupancy` | Feature/Manager/HotelOperationsTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php |
| GET | `/api/manager/notifications` | Feature/Admin/NotificationIsolationTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php |
| PATCH | `/api/manager/notifications/{id}/read` | Feature/Admin/NotificationIsolationTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php |
| GET | `/api/manager/activities` | Feature/Manager/AlertActivityTest.php; Feature/Manager/CP02IR03TenantIsolationTest.php; Feature/Admin/CP02IR04TenantBoundaryTest.php |
| GET | `/api/receptionist/dashboard` | Feature/Reports/RoleDashboardTest.php |
| GET | `/api/receptionist/rooms` | Feature/Receptionist/RoomOperationsTest.php |
| GET | `/api/receptionist/rooms/available` | Feature/Receptionist/RoomOperationsTest.php; Feature/Receptionist/CP04AvailabilityOccupancyTest.php |
| PATCH | `/api/receptionist/rooms/{id}/status` | Feature/Receptionist/RoomOperationsTest.php; Feature/Receptionist/CP04AvailabilityOccupancyTest.php |
| GET | `/api/receptionist/availability/checkin-dates` | Feature/Customer/AvailabilityCalendarTest.php |
| GET | `/api/receptionist/availability/checkout-dates` | Feature/Customer/AvailabilityCalendarTest.php |
| GET | `/api/receptionist/reservations` | Feature/Receptionist/RoomOperationsTest.php; Feature/Payments/CP03AggregateIntegrityTest.php; Feature/Payments/CP03IR01PaymentProjectionTest.php |
| POST | `/api/receptionist/reservations` | Feature/Receptionist/WalkInTest.php; Feature/Receptionist/WalkInAccountIntegrityTest.php (promoted account regressions); Feature/Receptionist/CP04WalkInRollbackTest.php; Feature/Receptionist/CP04BookingAtomicityTest.php; Concurrency/InventoryAndPaymentRaceTest.php; Feature/Receptionist/CP04WalkInCalendarTest.php; Feature/Receptionist/CP04WalkInCalendarBoundaryTest.php |
| PATCH | `/api/receptionist/reservations/{id}/confirm` | Feature/Receptionist/ReservationLifecycleTest.php; Feature/Receptionist/CP04BookingAtomicityTest.php |
| PATCH | `/api/receptionist/reservations/{id}/cancel` | Feature/Receptionist/ReservationLifecycleTest.php; Feature/Receptionist/CP04BookingAtomicityTest.php |
| PATCH | `/api/receptionist/reservations/{id}/check-in` | Feature/Receptionist/ReservationLifecycleTest.php; Feature/Receptionist/CP04BookingAtomicityTest.php; Feature/Receptionist/CP04InventorySafetyTest.php |
| PATCH | `/api/receptionist/reservations/{id}/check-out` | Feature/Receptionist/ReservationLifecycleTest.php; Feature/Receptionist/CP04BookingAtomicityTest.php; Feature/Receptionist/CP04AvailabilityOccupancyTest.php |
| GET | `/api/receptionist/reports` | Feature/Reports/HotelReportTest.php |
| GET | `/api/super_admin/dashboard/metrics` | Feature/SuperAdmin/DashboardTest.php |
| GET | `/api/super_admin/users` | Feature/SuperAdmin/UserControllerTest.php |
| POST | `/api/super_admin/users` | Feature/SuperAdmin/UserControllerTest.php; Feature/Admin/CP02IR03WriteBoundaryTest.php |
| GET | `/api/super_admin/users/{id}` | Feature/SuperAdmin/AdministrativeOperationsTest.php |
| PUT | `/api/super_admin/users/{id}` | Feature/SuperAdmin/UserControllerTest.php; Feature/SuperAdmin/UserUpdateIntegrityTest.php; Feature/Auth/CredentialLifecycleTest.php; Feature/Admin/CP02IR03WriteAuthorizationTest.php; Feature/Admin/CP02IR03WriteBoundaryTest.php |
| PATCH | `/api/super_admin/users/{id}/activate` | Feature/SuperAdmin/UserControllerTest.php; Feature/Admin/CP02IR03WriteAuthorizationTest.php |
| PATCH | `/api/super_admin/users/{id}/deactivate` | Feature/SuperAdmin/UserControllerTest.php; Feature/Admin/CP02IR03WriteAuthorizationTest.php |
| POST | `/api/super_admin/users/{id}/reset-password` | Feature/SuperAdmin/UserControllerTest.php; Feature/SuperAdmin/PasswordResetSecurityTest.php; Feature/SuperAdmin/RecoveryDeliveryTest.php; Concurrency/CredentialRaceTest.php; Feature/Admin/CP02IR03WriteAuthorizationTest.php |
| DELETE | `/api/super_admin/users/{id}` | Feature/SuperAdmin/AdministrativeOperationsTest.php; Feature/Auth/CredentialLifecycleTest.php; Feature/Admin/CP02IR03WriteAuthorizationTest.php; Feature/Admin/CP02IR03WriteBoundaryTest.php; Feature/Payments/CP03IR01AccountOwnershipTest.php |
| GET | `/api/super_admin/hotels` | Feature/SuperAdmin/HotelControllerTest.php |
| POST | `/api/super_admin/hotels` | Feature/SuperAdmin/HotelControllerTest.php; Feature/Admin/CP02IR03WriteBoundaryTest.php; Feature/SuperAdmin/CP05RelationshipTest.php |
| GET | `/api/super_admin/hotels/{id}` | Feature/SuperAdmin/AdministrativeOperationsTest.php |
| PUT | `/api/super_admin/hotels/{id}` | Feature/SuperAdmin/HotelControllerTest.php; Feature/Admin/CP02IR03WriteBoundaryTest.php; Feature/SuperAdmin/CP05RelationshipTest.php |
| DELETE | `/api/super_admin/hotels/{id}` | Feature/SuperAdmin/HotelControllerTest.php; Feature/SuperAdmin/KnownDataIntegrityDefectsTest.php (delete); Feature/Admin/CP02IR03WriteBoundaryTest.php; Feature/SuperAdmin/KnownDataIntegrityDefectsTest.php; Feature/SuperAdmin/CP05RetentionTest.php; Feature/SuperAdmin/CP05RelationshipTest.php; Feature/SuperAdmin/CP05IR01DeletionTest.php |
| GET | `/api/super_admin/logs` | Feature/SuperAdmin/AdministrativeOperationsTest.php; Feature/Admin/CP02IR03AuditAuthorizationTest.php |
| GET | `/api/super_admin/logs/{id}` | Feature/SuperAdmin/AdministrativeOperationsTest.php; Feature/Admin/CP02IR03AuditAuthorizationTest.php |
| POST | `/api/super_admin/backups/full` | Feature/SuperAdmin/BackupAuthorizationTest.php (HTTP denial only); Support/create-application-archive.php (service-level positive, not HTTP); Feature/SuperAdmin/CP05BoundaryTest.php (mocked command); Feature/SuperAdmin/CP05BackupSafetyTest.php (service); Feature/SuperAdmin/CP05IR01BackupArchiveTest.php (service, mocked command); Feature/SuperAdmin/CP05IR01BackupSourceTest.php (source selection) |
| POST | `/api/super_admin/backups/hotel/{hotelId}` | Feature/SuperAdmin/AdministrativeOperationsTest.php; Feature/SuperAdmin/CP05BoundaryTest.php |
| GET | `/api/super_admin/backups` | Feature/SuperAdmin/BackupAuthorizationTest.php (HTTP denial only); Feature/SuperAdmin/CP05BoundaryTest.php |
| GET | `/api/super_admin/backups/{id}/download` | Feature/SuperAdmin/AdministrativeOperationsTest.php; Feature/SuperAdmin/CP05BoundaryTest.php; Feature/SuperAdmin/CP05IR01BackupArchiveTest.php (failed archive denial) |
| GET | `/api/super_admin/settings/system` | Feature/SuperAdmin/SettingsOperationsTest.php |
| PUT | `/api/super_admin/settings/system` | Feature/SuperAdmin/SettingsOperationsTest.php |
| POST | `/api/super_admin/settings/system` | Feature/SuperAdmin/SettingsOperationsTest.php; Feature/Admin/CP05MediaSafetyTest.php; Feature/SuperAdmin/SystemLogoDefectTest.php |
| GET | `/api/super_admin/settings/hotel/{hotelId}` | Feature/SuperAdmin/SettingsOperationsTest.php |
| PUT | `/api/super_admin/settings/hotel/{hotelId}` | Feature/SuperAdmin/SettingsOperationsTest.php |
| GET | `/api/super_admin/notifications` | Feature/SuperAdmin/AdministrativeOperationsTest.php |
| PATCH | `/api/super_admin/notifications/{id}/read` | Feature/SuperAdmin/AdministrativeOperationsTest.php |


Final reconciliation: all mapped test files have executed in their respective suites; this is not proof each mapped route was positively exercised. Full backup and global backup list HTTP positive coverage remain gaps; archive rehearsal invokes actual service only. See [final handoff](CP01-REVIEW-HANDOFF.md).

Historical CP01 F07 identified nine pairs lacking demonstrated successful HTTP behavior. CP02 B01 adds owned refund HTTP positive controls (synthetic provider; terminal outcome/revalidation still CP03), and IR01-A adds staff PUT/DELETE positives. Six pairs still lack demonstrated successful HTTP behavior: webhook, room GET/PUT/DELETE, global backup GET/full POST. Defect-triggering success is not an accepted positive oracle. Carry positives into relevant fix checkpoints. CP02 independent review at 6f8762c verified 112/112 runtime mappings. Revised exact candidate runtime comparison remains a final verification gate.
