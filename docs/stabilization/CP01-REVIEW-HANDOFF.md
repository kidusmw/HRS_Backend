# CP01 test and audit review handoff

Verified evidence at 1310acdbeeb02a965da379c39439c02dc5f75928:
- Actions run https://github.com/kidusmw/HRS_Backend/actions/runs/51592523072
- SQLite and MySQL: 129 baseline cases passed, 623 assertions each, no test warnings.
- 5 regression cases failed on both engines as expected (B01, B03, B04, B06, B09).
- All 4 MySQL race cases failed: two walk-ins created two overlapping reservations; online plus walk-in created two; one duplicate callback threw after one successful reservation; two refund requests reached the fake provider. 52 assertions. No external financial calls.
- These are observed schedules, not exhaustive safety proof.

This follow-up adds candidate baseline coverage for manager and receptionist reports, hotel backup export and download, and administrator payment isolation. Adds defect regressions for historical booked revenue and month-boundary conservation (B05), unverified privileged OAuth linking and internal exception exposure (T06), and a newly identified backup integrity issue (provisional T13): full backup ignores command exit code and may reuse a stale archive. T13 requires source and CI review before severity/priority finalization.

Reporting oracle: booked revenue (not cash settlement), unchanged reservation total despite current price edits; existing booking price calculation bills check-in through night before checkout. No wider accounting-policy change approved. OAuth oracle: unverified external identity cannot obtain a privileged local account or rotate its tokens. No new linking feature or provider protocol implementation. Backup tests use synthetic artifacts and fake storage; full backup command failure is simulated. Hotel export is not a demonstrated restorable database backup.

## Independent reviewer assignment

Review exact tip and complete diff against main baseline 956bef751c6c697a23d44701b0b6945da0299680. Verify test route contracts, fixture validity, isolation, authentication, date/price/status oracles, provider fakes, warning enforcement, database guards, and observed concurrency evidence. Challenge false passes, missing negative cases, and premature closure. Inspect all existing audit findings, including untested ones. Review the new CI run before rendering PASS/REQUEST_CHANGES; expected red tests should demonstrate named defects rather than broken fixtures. Report severity, path/line, evidence, reproduction, and smallest necessary correction.

Remaining gates: full source/endpoint traceability, repeated concurrency verification and protocol review, actual disposable MySQL backup/restore rehearsal (no restore route added), OAuth state/subject binding policy and callback cases, mutation testing (no dependency installed yet), and independent review. Do not claim completion or merge. No production logic modified in this follow-up. No real provider contact, live data, or deployment.
