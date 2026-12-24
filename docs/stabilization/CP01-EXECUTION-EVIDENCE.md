# CP01 evidence continuation

Run #6 at 9471b71f9b4e8006ffb4069af71d43ba22a3f6d2: https://github.com/kidusmw/HRS_Backend/actions/runs/51594744343
- 138 normal tests passed, 676 assertions, zero test warnings on each engine. Receptionist date parity correction verified.
- Ten ordinary regressions failed on both engines (20 assertions each); four concurrency regressions failed again (52 assertions).
- Targeted tenant-isolation mutant killed (original 1 passed / 8 assertions, mutant failed on 2 vs 1 records).
- MySQL source dump and restore commands succeeded, byte comparison failed at line 18 before relationship verification. No restoration equivalence claim.

Follow-up: retain mandatory byte comparison, copy source schema defaults, verify financial relationship before comparison, report differing lines (suppress INSERT/REPLACE row contents). Exact root cause not established. No production code modified in this follow-up.

New auth coverage: signed verification and replay, invalid/expired signatures/hash, reset response parity and throttling, reset token expiry and account binding, bearer token revocation, profile allowlist and authenticated access. Public verification validation plus T02 amount/currency and refunded-state regression candidates use synthetic HTTP fakes only. No claim of live provider exploitability or full auth coverage. All new tests pending CI; independently review exact diff and actual logs. Spatie archive recovery, remaining routes and broader mutation testing remain outstanding.
