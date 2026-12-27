# HRS development and integration workflow

Status: owner-approved workflow direction; this tooling branch requires CI qualification before integration.
Applies to HRS_Backend and follows the current HRS_Frontend integration model.

## Permanent branches

- main: independently reviewed and owner-approved checkpoint baseline; no routine direct implementation.
- develop: integration and phase qualification; keep aligned with the latest approved main before starting a new phase.
- Short-lived branches from develop: feat/, fix/, refactor/, ci/, docs/, tooling/. A bounded legacy stabilization branch may be retained until its frozen review and integration are completed.

## Development cycle

1. Start from the exact current develop tip. State scope, expected business invariants and evidence.
2. Implement in a descriptive branch; keep source and test changes reviewable.
3. Run ordinary fast SQLite verification on pushes and open a PR into develop. Verify the PR merge result as well as the branch candidate.
4. Review actual execution logs and structured scenario identities, preserve known regressions visibly, require no new unintended failures, all applicable baseline tests, mutation controls, route inventory and scoped Pint to pass. Known regressions are not automatically accepted or suppressed by a numerical count. Record explicit checkpoint disposition.
5. Integrate qualified increments into develop; ordinary increment integration does not constitute independent phase approval or authorization to deploy.
6. At checkpoint completion, freeze exact commit and evidence; independent review of the combined phase, resolve required findings, then seek owner approval for develop-to-main PR.
7. Preserve evidence and confirm ancestry, open PR dependencies, protection and deployment mappings before deleting completed temporary branches. Never discard unique unmerged work, force-push permanent branches, or bypass a failed check.

## CI

The fast verification implementation is sourced from CP04 94a81b458872e6f719a50e3db570ee52e24cf31d, already qualified on that revision. This branch retains the original CP02 M05 source anchor and exactly the same six mutation definitions as current main; no CP04 business code is imported. Push triggers include permanent, ordinary implementation and historical checkpoint branches. PR checks target develop and main, use the normal pull_request event and test the merge candidate with read-only repository permission. Both push and PR results can exist for the same change; their commit identities may differ. No privileged pull_request_target execution. Retain manual PCOV/Xdebug and optional database qualification. Existing regression job remains failing for known cases; no automatic merge or bypass. Existing separate Boost dependency qualification is not changed in this batch.

## Transition holds

Backend develop was fast-forwarded from bf6d9e3ed7ff1ee69c8ac1386bcebf98b85dfdaf to approved main 8efd6b8da51832c0cdb2723429491c58cb30ec8e without rewriting history. Frozen CP03 PR #59 9b1aacc61d21508f18a83ebe04f46997a2a89042, CP04 PR #60 94a81b458872e6f719a50e3db570ee52e24cf31d and original PR #54 remain unchanged pending combined independent review. Reconcile tooling differences and M05 anchor after review, run fresh combined qualification before integration. No Chapa, production database, business policy, application code, deployment or branch deletion authorized here. Branch protection details and external deployment mappings are not fully accessible through the current connection; confirm before release or deletion. Frontend workflow remains unchanged.
