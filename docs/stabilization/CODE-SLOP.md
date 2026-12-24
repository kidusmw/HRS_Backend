# Code quality findings — initial source review

Baseline `956bef751c6c697a23d44701b0b6945da0299680`. Findings are code evidence, not claims that code was AI-generated. No runtime profiling or exhaustive dead-code analysis was performed.

| ID | Severity | Source / evidence | Minimal correction and verification |
|---|---|---|---|
| S01 | Medium | [LoginController login/handleGoogleCallback](https://github.com/kidusmw/HRS_Backend/blob/956bef751c6c697a23d44701b0b6945da0299680/app/Http/Controllers/Api/Auth/LoginController.php): duplicated role-to-ability switch and token rotation/login logging. | Single existing auth helper for role abilities; assert every role's stored abilities through both flows. |
| S02 | High | [RoleMiddleware::handle](https://github.com/kidusmw/HRS_Backend/blob/956bef751c6c697a23d44701b0b6945da0299680/app/Http/Middleware/RoleMiddleware.php): manually resolves bearer token to a local user, explicitly to handle test harness identities; request user remains unchanged. | Rely on one framework-authenticated principal; test conflicting session/token identities, expiry and revoked tokens. See T01. |
| S03 | Medium | [MetricService](https://github.com/kidusmw/HRS_Backend/blob/956bef751c6c697a23d44701b0b6945da0299680/app/Services/MetricService.php): identical active reservation conditions repeated and monthly loops materialize rows. | Share predicates only after date/status semantics are settled; preserve metrics contract and measure query count. |
| S04 | Medium | [HotelResource::toArray](https://github.com/kidusmw/HRS_Backend/blob/956bef751c6c697a23d44701b0b6945da0299680/app/Http/Resources/HotelResource.php): rooms()->count() on each resource plus unused UserRole import. | withCount('rooms') at collection boundary, consistent fallback for single resources; assert counts and bounded queries. |
| S05 | Medium | [HotelController::destroy](https://github.com/kidusmw/HRS_Backend/blob/956bef751c6c697a23d44701b0b6945da0299680/app/Http/Controllers/Api/SuperAdmin/HotelController.php): manually deletes relations already subject to cascades; no surrounding transaction. | Remove redundant deletion only after financial retention/atomicity rules are fixed (B04). |
| S06 | Low | [ChapaWebhookController::handle](https://github.com/kidusmw/HRS_Backend/blob/956bef751c6c697a23d44701b0b6945da0299680/app/Http/Controllers/Api/ChapaWebhookController.php): stale docblock says signature verification should be added, but action verifies it; duplicate case variants of header names. | Correct misleading comment and normalize header handling; preserve bad-signature rejection tests. |
| S07 | Medium | [UserController::index](https://github.com/kidusmw/HRS_Backend/blob/956bef751c6c697a23d44701b0b6945da0299680/app/Http/Controllers/Api/SuperAdmin/UserController.php): per_page 0 or >10000 loads all users. | Decide existing UI pagination contract before bounding resource use; test maximum and invalid inputs. |
| S08 | Medium | [UserResource::toArray](https://github.com/kidusmw/HRS_Backend/blob/956bef751c6c697a23d44701b0b6945da0299680/app/Http/Resources/UserResource.php): lastActiveAt is created_at, not last activity. | Establish intended source or return honest unknown per client contract; test login after creation. |
| S09 | Low | [CreateReservationIntentAction::execute](https://github.com/kidusmw/HRS_Backend/blob/956bef751c6c697a23d44701b0b6945da0299680/app/Actions/Payments/Chapa/CreateReservationIntentAction.php): unused ReservationAlreadyPaidException import and captured unused hotel in transaction. | Remove unused import/capture while retaining existence validation; static analysis and intent tests. |
| S10 | Medium | [AvailabilityController::show](https://github.com/kidusmw/HRS_Backend/blob/956bef751c6c697a23d44701b0b6945da0299680/app/Http/Controllers/Api/Customer/AvailabilityController.php): overlap predicate repeated in SQL and PHP, loads all matching reservations; similar predicates in intent and webhook. | Use one verified interval rule after B02, avoid duplicate processing; test date boundaries and query count. |

No mass formatting/refactoring, dependency upgrades or Rust changes are authorized by this audit.

## CP01-R01 addition

| ID | Severity proposed | Evidence | Acceptance |
|---|---|---|---|
| S11 | High | F02 Receptionist/ReservationController.php:135 and invalid-payment log include full request, including guest contact and special requests. Source-confirmed logging scope, not proof of external disclosure. | CP02: minimize/redact guest and credential data, preserve operational correlation, test synthetic sensitive values in logs; coordinate T08/T18. |
