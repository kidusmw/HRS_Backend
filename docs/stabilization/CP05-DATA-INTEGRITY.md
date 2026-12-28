# CP05 — Data integrity and retention

Start: 6d46665bbc78d38c1b3f826daed95bf353151196, verified develop post-merge run 52199916028 (551 baseline/3287 assertions, 27 failed/4 passed/98 regression assertions, six mutation controls, 113 routes, Pint 157 clean, five complete manifests). PR62 integrated reviewed partial CP03/CP04; original PRs 54/59/60 superseded and closed, exact reviewed commits retained in develop ancestry. Main unchanged.

## Scope and sequence
A: B04 financial retention and interrupted destructive operations. Existing three RED cases plus new supplemental tests. Deny deletion that would destroy or sever any payment evidence (including refunded, pending, failed or initiated; consistent with CP03 XI-01), protect checked-in guests even past scheduled checkout, keep unused inventory deletion working. Check reservation-intent ownership before hotel deletion. Atomic current-authority checks and all related database writes; no archive feature, provider calls or schema migration in this first batch. Preserve existing confirmed-stay guard and assess other active statuses against existing booking policy. Physical concurrent writers and DB constraints remain a separate PostgreSQL qualification.
B: S05/T10/T12 relationship consistency, reconcile already implemented CP02 protections before changing source.
C: T14 partial settings updates.
D: T16/T17 media identity, bytes and replacement integrity, storage abstraction suitable for later R2 qualification.
E: T13 backup integrity, list/full positives, archive safety and target-scoped restore authorization.
F: full verification, promote unchanged passing regressions, independent review and qualified PR into develop.

## A RED
Add CP05RetentionTest.php with five financial-history/intent cases, two checked-in cases, one final-deletion failure injection, two authorized unused-inventory controls. Predicted eight additional failures, two passing controls; actual execution required. Preserve 27 existing regressions, no application changes. The snapshot includes relevant hotel, room, user, reservation, intent, payment and audit tables; authentication token access timestamps excluded. No real provider calls.

## Deferred architecture
Intended demo hosting Vercel, Neon PostgreSQL, Cloudflare R2 and Cloudflare DNS; Nginx decision deferred. REST JSON contract retained. This is target architecture only, not authorization to provision, migrate or deploy. SQLite remains routine stabilization engine. Chapa/online holds including COM-02, FI-01–FI-07, XI-02, B03/B08/B10 remain open. No main promotion.

## Branch cleanup audit
At develop 6d46665bbc78d38c1b3f826daed95bf353151196: 33 backend refs including two permanent branches; 25 temporary branches have zero unique commits relative to develop. Six have unique commits and must not be deleted without preservation: ci/invariant-evidence-diagnostic-rehearsal 5f9c295d69d6f29d37ffc07830c0e286bbf07fbd; ci/invariant-evidence-red-replay 570a23d630a3d7d2c18757f486e1e1f024e17433; fix/cp02-pint-rehearsal d3a00908a860007220dcd09649dd66609eebab11; fix/cp03-pint-rehearsal 3fdbae55acc852fff9688d533dadb8e064605961; docs/v1-tooling-roadmap 25ff898a178dfd18eca2bd8bccd1f2db65e8ddb4; fix/cp02-docker-build 47409212d049aa1f284474b6bbb41286f4eeb0ec. Four rehearsals require archive before deletion, two useful branches require separate review. Branch deletion is unavailable via current connector; all refs retained. Reconfirm external branch dependencies and heads before manual deletion.
