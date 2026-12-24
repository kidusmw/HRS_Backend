# CP01 — consolidated independent review assignment

Status: REVIEW REQUIRED. No merge, no CP02 start, no claim of defect resolution.

Repository: kidusmw/HRS_Backend
Branch: stabilization/cp01-test-and-audit
Original baseline: 956bef751c6c697a23d44701b0b6945da0299680
Exact executable evidence commit: 4eb9c775cfc28055f854bf49eabc5cffb17445d8
Review candidate: the single documentation-only child of the tested commit on the named branch; reviewer must resolve its immutable SHA, verify parent and docs-only diff, and review that exact SHA. User-facing assignment pins the child SHA separately (a commit cannot contain its own hash).

## Evidence

Run 51613062622 (tested commit 4eb9c775cfc28055f854bf49eabc5cffb17445d8): https://github.com/kidusmw/HRS_Backend/actions/runs/51613062622. SQLite and MySQL baseline 233 passed / 1230 assertions each. Ordinary regressions 20 failed / 53 assertions each. MySQL concurrency 4 failed / 52 assertions. 257 unique cases; 24 reproduced scenarios, not distinct bugs. 2618 primary suite assertions (excluding repeat coverage and mutation). Coverage SQLite baseline: 4139/5282 lines (78.36%), 1099/1758 branches (62.51%), 180/342 methods (52.63%), 54/122 classes (44.26%), 362/21416 paths (1.69%). Six selected mutants killed. Runtime API 112/112 method/URI pairs, no differences after HEAD exclusion. Both restore gates passed. Artifact https://github.com/kidusmw/HRS_Backend/actions/runs/51613062622/artifacts/17777764803 (limited retention).

The tested diff has 94 changed paths over 23 commits; non-test/non-doc paths: workflow, two factories, users phone migration, receptionist report controller. Review both narrow production corrections for semantics and portability. No changes to payment/security/business defects, dependency lock or routes. No deployment.

## Reproduced scenario ledger (24 unique)

| ID | Test file / observed behavior | Count |
|---|---|---:|
| B01 | KnownPaymentDefectsTest: foreign refund reaches fake gateway | 1 |
| B03 | KnownPaymentDefectsTest: first room blocked despite alternative, allocation exception | 1 |
| B04 | KnownDataIntegrityDefectsTest: paid payment removed by hotel deletion | 1 |
| B05 | ReportingDefectsTest: historic revenue changes with room price; January allocation wrong | 2 |
| B06 | KnownPaymentDefectsTest: pending verification sets intent failed | 1 |
| B09 | KnownDataIntegrityDefectsTest: injected payment insert failure leaves reservation | 1 |
| T02 | PublicVerifyDefectsTest and VerificationReplayDefectsTest: amount/currency mismatch, refunded overwritten, intent-only 500, replay resets paid_at | 5 |
| T06 | OAuthSecurityDefectsTest: mocked unverified identity accepted; internal error exposed | 2 |
| T13 | BackupIntegrityDefectsTest: failed command reports stale artifact success | 1 |
| T14 | ManagerAndSettingsDefectsTest: omitted online flag becomes false | 1 |
| T15 | ManagerAndSettingsDefectsTest: override insert failure leaves cancellation | 1 |
| T16 | MediaIntegrityDefectsTest: hotel and room image path reused | 2 |
| T17 | SystemLogoDefectTest: same-extension logo replacement missing | 1 |
| B09 | InventoryAndPaymentRaceTest: two walk-ins overlap | 1 |
| B09/T05 | InventoryAndPaymentRaceTest: online and walk-in overlap | 1 |
| T05 | InventoryAndPaymentRaceTest: same-reference callback one succeeds, other throws; one reservation | 1 |
| T03 | InventoryAndPaymentRaceTest: duplicate refund sends two fake provider requests | 1 |
| Total | 20 ordinary + 4 concurrency | 24 |

Read exact logs before accepting each assertion; later assertions after first failure are not evidence. Do not count overlapping IDs or repeated database jobs as distinct bugs. T16 path alias confirmed, actual byte overwrite/deletion not independently tested. T06 mocked response, no real provider exploitation. Four races cover observed schedules only; direct action response labels are not HTTP outcomes. See [business](BUSINESS-DEFECTS.md), [technical](TECHNICAL-DEFECTS.md), [code quality](CODE-SLOP.md), [fix sequence](FIX-BACKLOG.md).

## Independent review requirements

1. Read full compare against original baseline and exact tested run; verify all 257 cases, fixtures, oracles, direct-action vs HTTP semantics, MySQL JSON portability, synthetic external interactions, database guards and warning enforcement. Reproduce in disposable CI only if authorized. Do not waive assertion failures or characterize defects as correct. In particular unavailable inventory HTTP 500 is a characterization, not desirable API contract.
2. Validate all 112 method/URI mappings against actual tests, distinguish denial-only, direct-action/service-level, and positive HTTP cases. Assess auth, tenancy, payment amount/currency, ownership and terminal states. Review baseline tests for weak assertions and omitted negative cases. Check whether the narrow reporting/migration changes preserve existing contracts.
3. Inspect four concurrency schedules, barriers and separate connections; reject claims of exhaustive safety or of two reservations in duplicate callback case. Review missing schedules and necessary fix-stage evidence.
4. Verify coverage numerator/denominator and exclusions. Do not infer system correctness from execution coverage or six selected mutation controls. Inspect mutation guard exactness, expected oracle and source restoration. Review why path denominator varies across runs. No arbitrary coverage threshold.
5. Review both restore scripts, package-generated archive, restricted fixture file tree, dump wrapper, reference snapshot, archive entry and SQL validation, target schema isolation, source/restored metadata and financial relationship. Do not equate controlled restore with production disaster recovery. T13 remains open; default backup naming, encryption, concurrent writes, external storage not covered.
6. Reconcile audit register and severity; confirm 9 business, 17 technical, 10 quality entries with duplicates/overlap; distinguish runtime evidence from static hypothesis or policy question. Check missing defects materially relevant to initial audit scope. Verify ordering/dependencies and propose minimal corrections. No scope expansion, Rust or feature additions.
7. Evaluate explicit remaining gaps (including Pint not verified, incomplete source audit, positive full backup/list HTTP, OAuth state/subject binding policy, identity mismatch/expiry, durable external/local recovery, date policy, historical migration upgrades). Decide which must block CP01 and which are safe to carry into named fix checkpoints. Do not require all known-defect regressions green for this test-audit milestone; do require genuine failures and no unrelated baseline failures. No safety claim for production.
8. Return independent verdict PASS or REQUEST_CHANGES for bounded CP01 audit only, exact reviewed SHA, findings prioritized Critical/High/Medium/Low with file/line, evidence, reproduction and smallest correction. Include residual limitations and proposed carry-forward, explicit merge recommendation. Do not edit files, merge, contact providers, deploy or start CP02.

## Author status

All execution gates requested for this bounded round passed except intentionally red defect suites. This is not independent approval. Historical evidence docs remain as dated records; this consolidated handoff supersedes their old pending labels. No further test expansion without review finding or fix-stage need. Formal closure and merge require owner authorization.

## Independent revision

REQUEST_CHANGES at 33b07e00b8892b8749ed20df1d0a573be611d9b1. Prior evidence accepted but cannot establish revised behavior. CP01-REVISION-01.md supersedes the review candidate and execution status above. HOLD until revised immutable candidate and exact CI evidence independently reviewed. No merge or CP02.
