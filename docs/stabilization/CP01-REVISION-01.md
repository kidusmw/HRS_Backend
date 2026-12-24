# CP01-R01 — bounded independent review remediation

Baseline 956bef751c6c697a23d44701b0b6945da0299680.
Independent REQUEST_CHANGES reviewed 33b07e00b8892b8749ed20df1d0a573be611d9b1.
Executable revision 2cd0234052e3aae8022fbd037b4aaef7a52dc6b1; documentation-only child is candidate. All findings open for recheck.

| Finding | Author correction | Status |
|---|---|---|
| F01 Critical | B04 extends room destruction; checked_out and checked_in paid relationships. | CI pending |
| F02 High | T18 foreign admin/manager account snapshots, association and unearned verification tests; S11 logging minimization. | CI pending |
| F03 High | T03 extends known refund outcome; fake HTTP 200 failed/pending/missing result, invocation and nonterminal invariant. | CI pending; live provider contract unverified |
| F04 High | Race reached/peer-window diagnostics; walk-in business conflict, no arbitrary exceptions/server errors, mixed winner linkage, duplicate refund exact known ineligible exception or success. | CI pending; not exhaustive, B07 recovery remains |
| F05 High | B09 injection event counter, server error, new/existing guest rollback and aggregate persisted state. | CI pending |
| F06 Medium | B10/T19–T21 guest count, expiry, exact reconciliation, currency and refund aggregation. | Source/policy; fix-stage acceptance |
| F07 Medium | Nine HTTP-positive gaps classified; staff detail mapping corrected. | Prior route match accepted; revised CI pending |
| F08 Medium | Narrow archive wording; strict entry/privilege controls CP05. | Controlled prior evidence accepted |
| F09 Low | B01 totals/B03 prices pinned, both blocked placements tested, factory checked_out, M04 token failure and location. | CI pending |

General workflow effective URL/socket/port guard strengthened. Separate Pint --test job on changed PHP files since original baseline; record real result without mass formatting.

Expected 267 unique cases: 233 baseline, 30 ordinary regression, four races. Ten added (two room, three account, three refund, additional B09 and B03 variants). One B03 placement may pass. Do not call 34 scenarios reproduced until logs verified. Counts, first failures, diagnostics, style and coverage await CI. No production defect fixes, provider calls, merge or CP02.

## Independent recheck

Review exact candidate against reviewed SHA and original baseline. Inspect F01–F09 delta and exact run logs. Verify red results are intended defects rather than fixture/setup errors; assess B03 placements independently. Challenge race loser and rollback oracles, including assertions not reached. Reconcile counts, coverage, style results and limitations. Return PASS/REQUEST_CHANGES, exact SHA, prioritized findings with paths/lines and evidence, minimum corrections, carry-forward and merge recommendation. Read only.
