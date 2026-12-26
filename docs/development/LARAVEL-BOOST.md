# Laravel Boost — development tooling

This branch proposes Laravel Boost v2.11.2 as a require-dev dependency for Laravel 12. See https://laravel.com/docs/12.x/boost.

## Local setup

Run `composer install` in a local development checkout, then `php artisan boost:install` and select the coding agents you actually use. For Codex, the project-local command is `codex mcp add laravel-boost -- php artisan boost:mcp` if the installer did not register it. Restart the agent and confirm its MCP tools are available. Generated agent configuration is local by default; do not include secrets. Use only a disposable local database and local development credentials. Do not expose Boost, Tinker or arbitrary database access in production. Production installs use `composer install --no-dev`. A GitHub connector alone cannot execute the application's local MCP server.

## Resolution and scope

Initial locked-only resolution failed (run 51937863316). The installed Laravel 12.33.0 and Guzzle 7.10.0 do not satisfy available non-blocked Boost releases. Boost 1.x was rejected by Composer advisory policy. No advisory exceptions or platform bypasses were added. Targeted resolution (run 51937979869) requested laravel/boost, laravel/framework and guzzlehttp/guzzle with their dependencies, --minimal-changes; it resolved Boost v2.11.2 and changed 23 existing package versions, adding six packages. This is **not** a pure dev-only lock change even though Boost itself is require-dev. Runtime Laravel remains on major 12. Production changes below must be reviewed before main integration; existing stabilization candidates must be reconciled and retested against any approved lockfile. No application code or existing stabilization workflow changed.

| Production package | Previous | Resolved |
|---|---|---|
| graham-campbell/result-type | v1.1.3 | v1.2.0 |
| guzzlehttp/guzzle | 7.10.0 | 7.19.1 |
| guzzlehttp/promises | 2.3.0 | 2.6.3 |
| guzzlehttp/psr7 | 2.8.0 | 2.13.8 |
| laravel/framework | v12.33.0 | v12.78.0 |
| laravel/prompts | v0.3.7 | v0.3.29 |
| laravel/serializable-closure | v2.0.5 | v2.2.0 |
| league/commonmark | 2.7.1 | 2.11.5 |
| league/flysystem | 3.30.0 | 3.36.0 |
| nesbot/carbon | 3.10.3 | 3.16.1 |
| phpoption/phpoption | 1.9.4 | 1.10.0 |
| symfony/error-handler | v7.3.4 | v7.4.27 |
| symfony/http-foundation | v7.3.4 | v7.4.27 |
| symfony/http-kernel | v7.3.4 | v7.4.27 |
| symfony/mailer | v7.3.4 | v7.4.27 |
| symfony/mime | v7.3.4 | v7.4.27 |
| symfony/polyfill-intl-idn | v1.33.0 | v1.43.0 |
| symfony/polyfill-php84 | v1.33.0 | v1.43.0 |
| symfony/polyfill-php85 | v1.33.0 | v1.44.0 |
| symfony/polyfill-time | new | v1.42.0 |
| symfony/process | v7.3.4 | v7.4.27 |
| symfony/routing | v7.3.4 | v7.4.27 |
| vlucas/phpdotenv | v5.6.2 | v5.8.1 |

Baseline audit during resolution reported 160 advisories in 22 packages; that finding is separate from the package install and must not be suppressed. Qualification includes exact lock validation, PHP 8.2/8.3 dev baseline and no-dev installs, command presence/absence, and a visible locked audit. Do not merge a failed or unreviewed runtime dependency change solely to obtain tooling.

## Qualification follow-up

First exact-lock runs 51938194235 and 51938217215: both PHP 8.2 and 8.3 production installations passed (Boost/MCP absent); development Composer install, discovery and platform checks succeeded but a grep on the public Artisan command list returned 1 before Pest. The smoke test now checks the actual command via help and a local read-only stdio initialize/tools-list exchange, not listing visibility. No dependency change in this follow-up.

Locked audit reports 26 advisories in firebase/php-jwt, laravel/pint, phpseclib/phpseclib, phpunit/phpunit and psy/psysh. The versions of these five are unchanged from main. A new comparison verifies actual advisory IDs against the pinned main SHA and keeps the strict audit job failing if any remain; a separate uncommitted targeted resolution probe tests whether current root constraints permit remediation. No advisory exemptions, production version changes or merge in this follow-up. No real MCP database mutations or provider traffic.

Second run 51962223087: direct invocation still failed because the exact installed Boost provider (df11f33496bb31fb6b452eb78550941c9208a3fc, BoostServiceProvider::shouldRun) intentionally enables only local or debug environments, excluding unit tests. Correct the smoke step to APP_ENV=local, with the same isolated in-memory SQLite, fake provider settings and APP_DEBUG=false. Ordinary tests remain in testing; production proof retains its no-dev install. Audit comparison at that execution: main 162 advisory IDs, candidate 28, zero newly introduced, 134 removed. Two Carbon advisories appeared since the first audit. Strict audit still fails; earlier resolution probe was blocked by the locked Pest/PHPUnit conflict. Expand only the disposable probe to include existing Pest and Carbon constraints; no lock changes or bypasses in this commit.

## Functional qualification and final targeted probe

Run 51962424013 at 9eba635a81184bec0f4acd8b2194d645a82d3c31: PHP 8.2 and 8.3 dev installations, real local stdio MCP initialize/tools/list (nine advertised tools), and SQLite baseline 233/1230 on each passed. Both no-dev installs passed. Main/candidate comparison 162/28 advisory IDs, no new IDs. Strict audit remains red. The disposable resolution probe identified locked Collision v8.8.2 as incompatible with patched Pest 3.8.x/PHPUnit 11.5.x; add Collision to the explicit allow-list, no root version changes or advisory bypass. Emit exact lock delta only if Composer resolves. This is an assessment, not authorization to adopt an arbitrary dependency update or a clean audit claim. Existing functional qualification applies to the unchanged lock only.

## Candidate lock — targeted security remediation

Run 51968576201, job 160677972187 resolved all 28 remaining advisory IDs without changing root manifest constraints or disabling security checks. Composer audit reported zero. The lock is reconstructed from exact Composer package records, order and metadata emitted by the resolver, with version deltas cross-checked. New candidate must independently pass locked install, strict audit, local MCP smoke and baseline tests. Add a disposable MySQL baseline check because the new lock changes runtime dependencies as well as test tooling. No application logic changed. Remove the now-completed disposable resolution job; retain strict audit and pinned-main comparison.

| Section | Package | Prior | Resolved |
|---|---|---|---|
| PROD | firebase/php-jwt | v6.11.1 | v7.3.1 |
| PROD | laravel/socialite | v5.24.0 | v5.33.0 |
| PROD | nesbot/carbon | 3.16.1 | 3.17.0 |
| PROD | nikic/php-parser | v5.6.1 | v5.10.0 |
| PROD | nunomaduro/termwind | v2.3.1 | v2.4.1 |
| PROD | paragonie/random_compat | v9.99.100 | — |
| PROD | phpseclib/phpseclib | 3.0.47 | 4.0.5 |
| PROD | psy/psysh | v0.12.12 | v0.12.24 |
| PROD | symfony/console | v7.3.4 | v7.4.27 |
| PROD | symfony/polyfill-php82 | — | v1.43.0 |
| DEV | brianium/paratest | v7.8.4 | v7.8.6 |
| DEV | fidry/cpu-core-counter | 1.3.0 | 1.5.0 |
| DEV | filp/whoops | 2.18.4 | 2.19.5 |
| DEV | laravel/pint | v1.25.1 | v1.30.7 |
| DEV | nunomaduro/collision | v8.8.2 | v8.10.0 |
| DEV | pestphp/pest | v3.8.4 | v3.8.7 |
| DEV | phpunit/php-code-coverage | 11.0.11 | 11.0.12 |
| DEV | phpunit/php-file-iterator | 5.1.0 | 5.1.1 |
| DEV | phpunit/phpunit | 11.5.33 | 11.5.56 |
| DEV | sebastian/comparator | 6.3.2 | 6.3.3 |
| DEV | theseer/tokenizer | 1.2.3 | 1.3.1 |

In particular firebase/php-jwt 6 → 7 and phpseclib 3 → 4 are transitive major upgrades through Socialite. Baseline and mocked OAuth tests do not prove live provider behavior; qualify the frozen security and financial suites after dependency reconciliation. Existing stabilization branches remain unmerged. No live provider calls.
