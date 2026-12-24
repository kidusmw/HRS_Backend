# Fix backlog and execution order

Scope: stabilize current Laravel/PHP behavior; no new features, Rust, architecture redesign, or dependency upgrade. Baseline `956bef751c6c697a23d44701b0b6945da0299680`; tests-first candidate followed by this documentation. All items OPEN unless explicitly marked fixed and independently verified. Source evidence and acceptance cases live in the linked documents.

| Batch | IDs | Goal |
|---|---|---|
| 0 | Test audit | Run Pest, Pint and isolated MySQL; correct test-only blockers, review tests against original contracts. |
| 1 | B01, T01, T06–T09 | Authorization, OAuth and credential safety. Start with refund ownership, no external call before authorization. |
| 2 | T02–T05, B06–B07 | Payment transitions, replay and external/local failure handling. Provider mocks only. |
| 3 | B02–B03, B08–B09, S10 | Booking correctness, date policy and allocation race tests. |
| 4 | B04, S05, T10, T12 | Data retention and atomic tenant/staff relationships. |
| 5 | B05, S03–S04, S07–S08, T11 | Reporting correctness and database/test parity; measure query costs. |
| 6 | S01–S02, S06, S09 | Small verified cleanup; close duplicates with corresponding security fixes. |

Every fix: reproduce in failing test; make smallest PHP change; demonstrate passing focused and full suites; document policy decisions and known residual risks; independent review before merge. Never weaken assertions to make defects pass.

Audit coverage: all baseline test files and selected auth, admin, superadmin, availability, reservation, payment, factory, migration and reporting source. Remaining controllers/services, policies, seeders, requests, resources, config, backup/notification flows and full migration chains still require inspection. A recursive file inventory is not equivalent to full source review.

References: [Test audit](TEST-AUDIT.md), [Code slop](CODE-SLOP.md), [Business defects](BUSINESS-DEFECTS.md), [Technical defects](TECHNICAL-DEFECTS.md).

## Follow-up sequencing (proposed)

Add T15 to batch 3 (transactional reservation changes), T13 to batch 4 (backup integrity), T14/T16/T17 to batch 4 (settings/media data integrity). Keep all open. T17 reproduced on both engines; severity and ordering are provisional. Original batches and acceptance criteria remain authoritative until independently reviewed. Do not confuse 24 reproduced scenarios with 24 distinct defects.


## Proposed checkpoint correspondence

CP01 = batch 0 (current; review pending); CP02 = batch 1; CP03 = batch 2; CP04 = batch 3 plus T15; CP05 = batch 4 plus T13/T14/T16/T17; CP06 = batch 5; CP07 = batch 6; CP08 = final stabilization verification. Dependencies override numbering: financial history and security risks must not be deferred merely for cosmetic ordering. No CP02 implementation or merge authorized by this handoff. Pint execution remains unverified; do not mass-format existing source. All 36 register entries (9 business, 17 technical, 10 code quality) remain open, with overlapping IDs, not 36 distinct proven defects.

## CP01-R01 superseding disposition

42 overlapping register entries (10 business, 21 technical, 11 quality), not distinct proven bugs. B04/T03 extended without new IDs. All open; revised CI pending.

| CP | Required carry-forward |
|---|---|
| CP02 | B01, T01, T06–T09, T18, S11; early T08 credential audit regression; token expiry, principal integrity, OAuth binding and verification; staff positive HTTP mutations. |
| CP03 | T02–T05, B06–B07, T19–T21; provider outcome, minor units, currency, expiry, stale delivery, public verify vs webhook, durable external/local recovery, positive webhook/refund HTTP. |
| CP04 | B02/B03/B08/B09/B10, S10, T15; distinct online competitors, guest count, quote/capacity/date policy, loser outcomes, unavailable-inventory error contract, room detail/update positives. |
| CP05 | B04 hotel AND room retention prerequisite, S05, T10/T12–T14/T16/T17; room deletion, staff relationships, backup list/full positives, strict archive entry names and target-scoped restore privileges. |
| CP06 | B05, S03/S04/S07/S08, T11; historical revenue, migration upgrades and query performance. |
| CP07 | S01/S02/S06/S09, related duplicate findings. |
| CP08 | Remaining source review and final stabilization verification. |

No application fixes or merge in CP01 revision.
