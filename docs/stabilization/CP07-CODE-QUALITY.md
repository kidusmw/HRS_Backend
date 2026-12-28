# CP07 — Bounded code-quality cleanup

Base: 50acbe9bbd3bae6f53f825588e9fb1989525b0a9, independently reviewed CP06 original candidate corrected by IR01; new CP06 candidate qualified at 683 tests/4106 assertions but independent reapproval pending. Owner directed combined CP06 and CP07 independent review. CP07 branch is stacked on frozen CP06, not merged into develop. CP06 PR #66 stays frozen.

## Scope and disposition

- S01: duplicate password and Google login token rotation, role abilities and login audit. Preserve exact password abilities for all five roles and Google client-only eligibility, existing transaction and verification boundaries, method-specific audit metadata and response/cache semantics. Add preservation controls before refactoring.
- S02: duplicate of CP02 T01/T07 single-principal correction. RoleMiddleware already delegates to EnsureVerifiedAccount, which validates AuthenticatedCredential::matches and active/verified request principal; PrincipalIntegrityTest and related CP02 controls already cover mixed credentials, expiry and revocation. No redundant production change.
- S06: correct stale webhook documentation and remove duplicate case variant only. Two distinct case-insensitive header names remain, any-valid signature and original body semantics unchanged; fake/no provider calls.
- S09: remove unused exception import, unused hotel local and transaction capture while retaining Hotel::findOrFail existence validation. Do not alter booking, quote, inventory or provider policy.

## CP07 preservation baseline

Add 11 cases (five password role abilities/rotation/audit, one bound Google client, four webhook signature controls, one hotel existence check) to existing permanent feature files, keeping all original test definitions unchanged. This is a behavior-preserving refactor, so these controls should already pass; do not manufacture RED failures. Expected 694 baseline tests; actual CI required. Preserve 17 inherited regression failure records, 4 controls, cache 6/30, 6 mutation controls, 113 routes, style and all complete manifests. No frontend, schema, dependency, CI configuration, provider or develop/main changes. No merge before combined independent approval and explicit owner authorization.

## CP07-A qualification and B cleanup candidate

Push run 52324056263 at 63f8b8e2cd9546453b84959de290e7b879901fd9: all 694 permanent tests/4174 assertions passed, cache 6/30; 17 inherited structured failure records identical to frozen CP06 excluding duration, regression 17 failed/4 passed/70 assertions; routes 113/113 and six selected mutation controls passed. Pint flagged one fully_qualified_strict_types issue in the new hotel existence control. Correct only class import/reference, preserving its assertion and behavior. No other baseline gate failed beyond known regressions and this formatting issue.

B: share private LoginController token rotation, unchanged role-ability mapping and audit logging across verified password and client-only Google paths inside the existing transactions; preserve method-specific audit metadata, response/cache behavior and credential security boundaries. S02 already addressed by CP02: no middleware changes; existing principal tests retained. S06 remove redundant case variant (case-insensitive header lookup), correct stale controller docblock; both distinct header names remain, original body and signature verification action unchanged. S09 remove unused exception import/local/capture, retain Hotel::findOrFail and intent semantics. No new provider behavior, no live calls. Expected 694/4174, 17 unchanged inherited failures and four controls, 190 Pint files clean (scope may change for touched files), 113 routes, six selected mutants. Actual CI required. CP06 branch and main/develop remain frozen. Combined independent approval and owner merge authorization required.

## CP07-B functional qualification and style correction

Push 52325668744 at 56feb1893dbf3b60a529c6f1f4578d735160c118: 694 permanent tests/4174 assertions, cache 6/30, regression 17 failed/4 passed/70 assertions, all 17 complete inherited structured records identical to CP06 excluding duration, routes 113/113, six selected mutant kills, five complete manifests. Pint found one pre-existing method-chain indentation issue in newly included CreateReservationIntentAction.php (192 files checked); correct indentation only, no changed PHP tokens or tests. Final exact-head branch and actual PR merge qualification required. Open a combined draft PR to develop; retain CP06 PR #66 and its frozen SHA as review provenance, not as a separate merge path. Independent combined approval and owner authorization still required.
