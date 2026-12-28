# CP07 — Bounded code-quality cleanup

Base: 50acbe9bbd3bae6f53f825588e9fb1989525b0a9, independently reviewed CP06 original candidate corrected by IR01; new CP06 candidate qualified at 683 tests/4106 assertions but independent reapproval pending. Owner directed combined CP06 and CP07 independent review. CP07 branch is stacked on frozen CP06, not merged into develop. CP06 PR #66 stays frozen.

## Scope and disposition

- S01: duplicate password and Google login token rotation, role abilities and login audit. Preserve exact password abilities for all five roles and Google client-only eligibility, existing transaction and verification boundaries, method-specific audit metadata and response/cache semantics. Add preservation controls before refactoring.
- S02: duplicate of CP02 T01/T07 single-principal correction. RoleMiddleware already delegates to EnsureVerifiedAccount, which validates AuthenticatedCredential::matches and active/verified request principal; PrincipalIntegrityTest and related CP02 controls already cover mixed credentials, expiry and revocation. No redundant production change.
- S06: correct stale webhook documentation and remove duplicate case variant only. Two distinct case-insensitive header names remain, any-valid signature and original body semantics unchanged; fake/no provider calls.
- S09: remove unused exception import, unused hotel local and transaction capture while retaining Hotel::findOrFail existence validation. Do not alter booking, quote, inventory or provider policy.

## CP07 preservation baseline

Add 11 cases (five password role abilities/rotation/audit, one bound Google client, four webhook signature controls, one hotel existence check) to existing permanent feature files, keeping all original test definitions unchanged. This is a behavior-preserving refactor, so these controls should already pass; do not manufacture RED failures. Expected 694 baseline tests; actual CI required. Preserve 17 inherited regression failure records, 4 controls, cache 6/30, 6 mutation controls, 113 routes, style and all complete manifests. No frontend, schema, dependency, CI configuration, provider or develop/main changes. No merge before combined independent approval and explicit owner authorization.
