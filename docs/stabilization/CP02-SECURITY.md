# CP02 — bounded V1 authorization fixes

Starting point bcd459845802b297c41d96ffaf44d51287618519 (CP01 frozen, pending independent recheck). Work on stabilization/cp02-security; no main merge.

## B01 candidate

Customer refund HTTP controller checks persisted reservation and intent ownership before invoking the refund action. At least one link required; every present link must resolve to the authenticated actor. Foreign, conflicting, missing or unlinked payments return the same 404. Existing owned reservation-only and intent-only payments supported. No new staff refund permission or role policy. Original B01 invariant promoted from Regression to Feature and strengthened with ownership topology, no outbound calls, unchanged persisted records, successful owned controls and unauthenticated/missing cases. Only synthetic gateway responses.

This is an endpoint authorization fix, not provider settlement or concurrency remediation. Direct action is internal and remains unchanged; CP03 still owns locking and terminal outcome validation. No new assertion that actual provider refund contract or the existing intent failed status is correct. Existing success contract is characterized for now. Other role/account-state policy belongs to T01/T07. Review whether ownership can change concurrently before action executes as part of financial locking work. B01 remains candidate until CI and independent verification.

Next: T08 credential logging and T18 walk-in account integrity (including snapshot repair), then remaining V1 authorization items. Fix one bounded batch at a time. No additional test-only expansion for its own sake.
