# CP02 — bounded V1 authorization fixes

Starting point bcd459845802b297c41d96ffaf44d51287618519 (CP01 frozen, pending independent recheck). Work on stabilization/cp02-security; no main merge.

## B01 candidate

Customer refund HTTP controller checks persisted reservation and intent ownership before invoking the refund action. At least one link required; every present link must resolve to the authenticated actor. Foreign, conflicting, missing or unlinked payments return the same 404. Existing owned reservation-only and intent-only payments supported. No new staff refund permission or role policy. Original B01 invariant promoted from Regression to Feature and strengthened with ownership topology, no outbound calls, unchanged persisted records, successful owned controls and unauthenticated/missing cases. Only synthetic gateway responses.

This is an endpoint authorization fix, not provider settlement or concurrency remediation. Direct action is internal and remains unchanged; CP03 still owns locking and terminal outcome validation. No new assertion that actual provider refund contract or the existing intent failed status is correct. Existing success contract is characterized for now. Other role/account-state policy belongs to T01/T07. Review whether ownership can change concurrently before action executes as part of financial locking work. B01 remains candidate until CI and independent verification.

Next: T08 credential logging and T18 walk-in account integrity (including snapshot repair), then remaining V1 authorization items. Fix one bounded batch at a time. No additional test-only expansion for its own sake.

## T08 candidate — credential-safe and atomic user updates

Exclude password from controller audit changes and allowlist existing non-credential fields at the user-update audit helper. Wrap user persistence, existing primary-admin synchronization and audit insertion in one database transaction. Existing role and assignment behavior is intentionally unchanged. Add focused HTTP positive control, direct helper credential exclusion, and injected hotel/audit write failures with refreshed raw snapshots. Historical audit records are not altered; existing exposed credentials and backup copies require separate operational assessment and rotation where applicable. This is not a general-purpose secret scrubber or concurrent assignment-locking protocol. CI and independent review remain required. Next: T18/S11 walk-in integrity.

## T18/S11 candidate — isolate walk-in contacts and minimize logs

Policy proposed for review: do not infer account ownership from contact email or phone. Every walk-in gets a distinct inactive, unverified client placeholder with a generated @walkin.local address and no account phone; retain the guest contact snapshot on the reservation and search it from receptionist listings. This preserves the existing non-null user relationship and repeat walk-in booking without silently attaching payment or reservation records to an unrelated existing account, including clients. It intentionally removes automatic association, account mutation and pre-claiming real contact credentials; no self-service claim/linking feature is introduced. Historic rows are unchanged. Frontend consumers must use the reservation guest contact fields, not the placeholder email/phone. Frontend compatibility and independent policy review remain gates; active status enforcement across all authentication paths is still T07/T09 scope. No public-facing guest account login is intended.

Remove raw request, raw payment values, guest email and validation-message text from explicit walk-in logs; retain actor, hotel, record IDs, and invalid field names. This is not global exception sanitization or the tooling rollout. Promote original T18 regression cases to Feature with stronger persisted ownership, non-vacuous verification and positive repeat-booking controls; add actual captured log assertions. Repair B09 raw snapshots and strengthen no-orphan user counts without fixing payment atomicity or overlap in CP02. Existing B09 failure remains a regression target. CI and independent review required. No main merge.

## T01 candidate — one authenticated principal

Role middleware uses the exact request principal authenticated by Sanctum, not a second token owner. Where an Authorization header is supplied, require that the guard's current persisted personal access token matches that bearer; reject session-plus-bearer (even same account) and malformed or unused credentials. Preserve valid session-only and bearer-only access, current role and active/verified checks. Token validity is delegated to Sanctum; no second principal lookup or independent expiry policy. The scope is role-protected routes; auth-only profile/customer routes remain T07. Test real staff writes, cross-hotel and mixed credentials, expiration, revocation and account state. No package installation. Independent review is consolidated at CP02 completion; task CI gates remain.
