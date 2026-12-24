# CP01 evidence continuation

Run https://github.com/kidusmw/HRS_Backend/actions/runs/51599923482 at 8e8b736847c315954d59f3fea8e1baff53d3bbb3: 183 baseline cases and 901 assertions per database, no warnings; 13 regressions failed on each engine, four concurrency failures reproduced, restore and targeted mutation passed. Logical restore only, not Spatie archive recovery.

This follow-up adds 14 baseline candidates (8 attendance/override, 4 settings, 2 notification) and two new regression candidates:
- T14 (provisional): Admin SettingsController uses filter_var(null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE), which may convert omitted boolean fields to false. Partial settings writes must preserve omitted values.
- T15 (provisional): Manager OverrideController saves reservation before override audit record; no shared transaction. Injected persistence failure must preserve original reservation state.

Attendance tests exercise documented first-login classification, not a new shift policy. Override tests do not approve arbitrary state transitions or change inventory policy. Other attendance uniqueness and state synchronization concerns remain review items. Ten new route mappings, 31 unmapped. All new cases await CI and independent review. No production modifications, deployment or merge.
