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

Add T15 to batch 3 (transactional reservation changes), T13 to batch 4 (backup integrity), T14/T16/T17 to batch 4 (settings/media data integrity). Keep all open. T17 pending CI; severity and ordering are provisional. Original batches and acceptance criteria remain authoritative until independently reviewed. Do not confuse 21 reproduced scenarios with 21 distinct defects.
