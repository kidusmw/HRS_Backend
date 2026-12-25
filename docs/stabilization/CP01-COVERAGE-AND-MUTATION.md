# CP01 measured coverage and mutation controls

Reference execution: https://github.com/kidusmw/HRS_Backend/actions/runs/51604314075 at aaf48001d28a283e39dedd904cd7798d2fb32a21. Both databases: 224 baseline cases passed, 1154 assertions each. Both regression jobs: 18 failing scenarios, 46 assertions each. MySQL races: four failing scenarios, 52 assertions. Synthetic logical restore and original single mutant passed. T17 confirmed: replacement of system PNG returns HTTP 200 but stored file missing. No production fix.

Candidate CI adds a SQLite Xdebug baseline coverage job, using existing locked dependencies. Collect executable statement and method counters, PHPUnit path coverage XML, HTML, text and Clover artifacts. Includes uncovered application source according to phpunit.xml. Excludes intentionally red defect/concurrency suites; no threshold until measured. Runtime route list compared to the 112 documented method/URI pairs, excluding HEAD aliases only; any difference fails and must be reconciled.

Update: pushes now collect line and method coverage with PCOV to keep CI fast. Xdebug PHPUnit path coverage runs only when the workflow is started manually (`workflow_dispatch`); use a manual run when path evidence is needed.

Mutation controls: M01 payment tenant filtering; M02 completed-stay review eligibility; M03 signed email verification; M04 password-reset token revocation; M05 occupied room guard; M06 overlapping reservation availability. Each isolated mutant requires passing original focused test, exact source shape, valid PHP, assertion failure matching an expected oracle, and source restoration. A survivor, wrong failure or infrastructure error fails the job. Six selected controls do not constitute a repository-wide mutation score.

All candidate measurements pending CI. No new application behavior, dependency changes, external financial calls or merge. Remaining: actual archive restoration, measured results reconciliation, review of mapping validity and broader untested paths, independent Codex review.
