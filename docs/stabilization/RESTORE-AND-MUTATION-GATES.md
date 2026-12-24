# Additional CP01 candidate gates

Run #5: MySQL 138 passed, SQLite 137 passed / 1 failed; both regression suites 10 expected failures; MySQL race suite 4 expected failures. https://github.com/kidusmw/HRS_Backend/actions/runs/51593687209

SQLite reporting discrepancy: Eloquent date casts may serialize midnight with a time component; SQLite text range with identical bare date bounds excludes such rows, unlike MySQL DATE conversion. Changed only two report date comparisons to whereDate inclusive bounds. Existing test remains unchanged. Runtime confirmation pending.

MySQL rehearsal: fresh job service, migrations, synthetic linked records, logical dump into a new schema in the same isolated container, compare ordered logical dumps and verify restored payment joins. No production access, no live backup, no destructive restore against original source. Does not exercise Spatie ZIP generation, encryption, media, point-in-time recovery, or application full-backup status handling.

Mutation smoke: run payment isolation test against original code, temporarily remove index tenant restriction in disposable SQLite CI, require failed assertion (not syntax error), restore source on exit. No dependency or committed mutant. One targeted mutant, not a mutation score. Broader automated mutation testing remains open.

Independent reviewer must examine exact-head diff, CI evidence and all remaining gaps. No merge or business fixes beyond date-comparison compatibility.
