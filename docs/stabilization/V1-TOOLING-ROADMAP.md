# StayFinder V1 — tooling and observability roadmap

Status: owner-selected planning backlog, 2026-12-24. Installation and activation are NOT authorized by this document.
Baseline for planning: Laravel 12, PHP ^8.2, CP02 snapshot d5c37ebc7421154ab9da9baa72125951cc4b43a1. Laravel already uses Monolog and includes Pail as a development dependency.

## Scope and sequencing

Keep CP02 focused on security and authorization, including T18/S11 sensitive-data logging remediation. The tooling work is separate: no Composer changes, application changes, migrations, telemetry exports, infrastructure provisioning or expenditure during this documentation step. V1 security and financial blockers retain priority. Stage order below is a proposal, not a release gate or commitment to activate every tool concurrently.

| ID | Selected tool | Intended environment | Adoption stage | Status |
|---|---|---|---|---|
| TOOL-01 | Laravel Boost | Isolated developer workspace | A | Planned |
| TOOL-02 | Laravel Telescope | Local development/test only by default | A | Planned |
| TOOL-03 | Structured Monolog JSON | App runtime; configurable output | B | Planned configuration of existing library |
| TOOL-04 | Laravel Context | HTTP requests and queued jobs | B | Planned configuration of existing framework |
| TOOL-05 | Laravel Pulse | Controlled staging, then production if useful | C | Planned evaluation |
| TOOL-06 | Laravel Nightwatch | Controlled staging, then managed production if approved | C | Planned evaluation |
| TOOL-07 | Vector | Log collection infrastructure | D | Planned |
| TOOL-08 | VictoriaLogs | Central log storage | D | Planned |
| TOOL-09 | Grafana | Restricted operational dashboards and exploration | D | Planned |
| TOOL-10 | OpenTelemetry | Controlled tracing/metrics instrumentation | E | Planned |

## A — Developer tooling

Boost: add as a development dependency on its own branch; review generated agent configuration and guidelines; restrict MCP/database/code execution to disposable local/test environments with synthetic data and least privilege. Never expose production credentials, databases or an unrestricted MCP endpoint. Verify actual coding-agent compatibility.

Telescope: install separately as development-only by default; inspect requests, jobs, queries and exceptions. Disable sensitive payload/header/binding capture or sanitize before storage; restrict dashboard access, prune data, and ensure production boot works without development packages. Pail remains available for local logs.

Acceptance: review dependency lockfile diff, install from lockfile in isolated CI, test both dev and no-dev boot, exercise authorized debugging with synthetic data and verify no production route or secret exposure.

## B — Logging foundation

Use existing Monolog JSON formatter with an opt-in structured channel appropriate to the deployment target; choose stderr only after checking runtime support. Define event names, severity, timestamps, service/environment, outcome, duration and safe internal correlation identifiers (request, reservation, payment). Laravel Context supplies request metadata and propagates appropriate context to queued work. Verify lifecycle cleanup in long-lived workers, request IDs on normal/error paths, job propagation and collision/trust boundaries. Do not label a UUID request ID as a distributed trace ID.

Prefer explicit allowlisted event fields. Never log credentials, tokens, authorization headers, cookies, raw request/response bodies, sensitive payment details or guest contact information. Review exception and SQL logging paths as well as explicit log calls. Keep financial/admin audit records separate from sampled operational telemetry; do not weaken audit durability or transaction semantics.

Acceptance: synthetic tests for valid JSON, correlation, context isolation, error paths, secret exclusion, level filtering and safe fallback. Retain original timestamps and message content for permitted records; never preserve unsanitized sensitive payloads. No external exporter required.

## C — Application performance monitoring

Pulse: evaluate self-hosted aggregates, slow requests/queries/jobs and resource usage, storage/retention cost, dashboard authorization and recorder sampling. Nightwatch: evaluate managed request/exception/query/job visibility, alerts, data residency/processing, pricing, quotas, redaction, sampling and agent deployment constraints. No account, subscription, payment or external transmission without separate approval.

These tools can overlap; do not assume all collectors should be active in production. Compare each in staging against a baseline, then together only if there is a measurable distinct benefit. Assess CPU/memory/latency, database writes, queue workload, data volume, cost and failure behavior. Define agreed overhead budgets before testing. Disable redundant recorders or defer a tool if it adds no value. Both remain on the owner-selected roadmap.

## D — Centralized logging

Proposed pipeline: application JSON logs -> Vector -> VictoriaLogs -> Grafana.

Validate deployment topology, log source/transport, authentication/TLS, buffered delivery, backpressure, bounded storage and retention, restricted access, and tenant isolation. Map timestamp/message and safe structured fields explicitly; avoid high-cardinality stream labels. Use LogsQL and Grafana Explore to reconstruct reservation/payment flows; design basic error rate and latency dashboards only once the emitted fields are verified. Test loss/duplication behavior, downstream outage, secret leakage, restoration and retention with synthetic data. Do not expose log endpoints publicly.

## E — OpenTelemetry

Evaluate PHP/Laravel compatibility and required extensions, instrumentation for HTTP, database, queues and outgoing gateway calls, W3C trace context propagation, sampling, exporter behavior and correlation between structured logs and real trace/span IDs. Select collector and traces/metrics backend only in a later approved decision. Avoid duplicate log export or duplicate APM instrumentation alongside Vector/Nightwatch. Redact attributes before export; use synthetic gateway traffic. Observability must fail safely and must not change payment, booking or authorization outcomes.

## Change controls

- Separate branches/commits and explicit approval per implementation stage; no installation as part of CP02 fixes.
- Review actual source and proposed diffs before implementation, preserve Composer lock reproducibility, and run appropriate Pest/CI suites and independent review.
- Do not merge or deploy from this roadmap. No production access, real guest/payment data, external telemetry or cost commitments without explicit approval.
- Rollout plans must include disable/rollback switches, access controls, retention, resource budgets and evidence from isolated environments.
- No Laravel AI SDK adoption, new AI features or Laravel/Rust migration implied.
- Tool selection is recorded; versions, hosting, pricing, compatibility, and concurrent activation remain unresolved until the relevant stage.

## Official reference entry points

- [Laravel Boost](https://laravel.com/docs/12.x/boost)
- [Laravel Telescope](https://laravel.com/docs/12.x/telescope)
- [Laravel Logging](https://laravel.com/docs/12.x/logging)
- [Laravel Context](https://laravel.com/docs/12.x/context)
- [Laravel Pulse](https://laravel.com/docs/12.x/pulse)
- [Laravel Nightwatch](https://laravel.com/nightwatch)
- [Vector](https://vector.dev/docs/)
- [VictoriaLogs](https://docs.victoriametrics.com/victorialogs/)
- [VictoriaLogs Grafana integration](https://docs.victoriametrics.com/victorialogs/integrations/grafana/)
- [OpenTelemetry PHP](https://opentelemetry.io/docs/languages/php/)

References are starting points; recheck installed versions and current requirements before executing any stage.
