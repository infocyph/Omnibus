# Omnibus — Runwire worker supervision consolidation

Status: planning only; implementation and hosted verification pending.
Base: main at `cb21ff45a4b126d77a70ad7b2e21a4dfbadb5257`.
Target: next compatible Omnibus release; proposed 4.1.0 if additive work warrants it. Version and publication require maintainer approval.

## Scope and upstream dependency

Coordinate with [Runwire process supervision parity](https://github.com/infocyph/Runwire/blob/feature/process-supervision-parity/qa/plans/runwire-process-supervision-parity.md) and [Foundation PR #24](https://github.com/infocyph/Foundation/pull/24). Native subprocess API improvements in Runwire 4.1 do not automatically replace Omnibus's forked PHP worker supervision. Use native Supervisor/WorkerGroup/WorkerContext for managed PHP workers, not ProcessRunner to serialize closures into external commands.

Current Composer: Runwire is optional, require-dev ^4.0.1 and suggested integration; required runtime dependencies are UID and PSR contracts. Preserve installability and functional messaging without Runwire, including standalone native pool where supported, unless maintainer explicitly approves a breaking dependency policy change. Existing constraints accept a compatible 4.1; no mandatory source migration merely to install it. Only raise the minimum optional version when new native API use actually requires it, update dev constraint, suggestion and runtime diagnostic together. No unreleased revision pins.

References: [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), [Omnibus feedback](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/omnibus.md), [Foundation tracker](https://github.com/infocyph/Foundation/blob/feature/foundation-production-remediation/qa/plans/foundation-production-remediation.md).

## Source-confirmed review candidates

- WorkerPool defaults to NativeWorkerPoolBackend and accepts explicit WorkerPoolBackend; native path owns pcntl fork/wait/reap, restart scheduling, stop signals, grace/escalation and lifecycle timers. RunwireWorkerPoolBackend already delegates fork lifecycle to native Supervisor, SelectLoop, WorkerGroup, RestartPolicy, WorkerRecyclePolicy and WorkerContext. Both are currently supported contracts.
- WorkerPool factory runs inside each child after process creation. Preserve fork-safe database/cache/broker resources and Runwire binding ownership; never construct them in the parent or carry borrowed request state across fork.
- RunwireWorkerPoolBackend maps finite pool restart budget to a one-year window and native backoff, detects budget exhaustion via exception message text, sets readiness/shutdown policy, and has its own parent lifecycle timer. Verify equivalence rather than assume it. Prefer native typed failure and lifecycle facilities where available; upstream request if missing.
- RunwireWorkerLifecycle::heartbeat is currently empty and stopRequested delegates to WorkerContext::stopping. Determine whether heartbeat has meaningful parent lease vs child activity semantics; do not map it to per-message request counters or invent child liveness guarantees. Native WorkerContext already exposes readiness, activity, stop and recycle APIs.
- Native backend is useful without Runwire; do not delete merely to reduce file count. Shared contracts and thin adapters are justified where needed; remove redundant helpers only when native ownership and parity are proven.

## Ordered implementation tracker

One logical batch = one commit; update tracker in same commit. GitHub-hosted Actions only; ubuntu-latest mandatory QA, analysis and security, PHP 8.4/8.5/8.6, stable/lowest dependency lanes, concurrency cancellation, no duplicate push/PR runs. Review current dependencies before implementation; analyzer fixes 50+ per batch where available. Performance/endurance workers may be deferred explicitly, but never omit required fork/lifecycle correctness or security tests. No automatic merge.

| Batch | Status | Work and exit evidence |
| --- | --- | --- |
| OM-RW00 | Plan committed; audit pending | Inventory worker/pool/lifecycle/backends and all Runwire 4.x imports, tests, docs, config and Foundation callers. Record actual source/method counts and public contracts, baseline native and managed backend behavior with hosted evidence. Verify existing optional package-free graph. |
| OM-RW01 | Open | Define backend behavior matrix: stop before/after start, stable slots/concurrency, clean exit/recycle vs crash, restart budget and backoff, readiness, signal restoration, graceful shutdown/escalation, lifecycle callback failure. Compare current native and Runwire tests; explicitly decide intended differences. Add shared backend contract cases rather than duplicate fixture suites. |
| OM-RW02 | Open | Native Supervisor integration: use existing native typed events/reasons, restart and recycle policy where equivalent; remove fragile message-string matching only when typed equivalent exists (or request upstream). Verify one-year window vs lifetime restart contract, backoff bounds/overflow, readiness timeout and stop semantics. Keep default native behavior unchanged unless explicit migration decision. |
| OM-RW03 | Open | Clarify heartbeat and cancellation ownership. Parent lifecycle/lease heartbeat must run even with idle workers, stop on failure, preserve originating exception and clean timer/supervisor state. Child adapter uses native WorkerContext stop/activity primitives only for equivalent contracts; avoid counting polls as jobs. Ensure graceful in-flight settlement, no duplicate acknowledgements and no unsafe cancellation during finalization. |
| OM-RW04 | Open | Consolidate duplicated process-management logic where a published Runwire API fits. Prefer native Supervisor for managed pools; retain standalone native backend for package-free users. If upstream exposes reusable primitives, assess actual reduction vs wrappers and coupling. Avoid automatic backend selection or silent fallback; any default change requires explicit compatibility decision. No external subprocess replacement of forked worker closures. |
| OM-RW05 | Open | Integrate published Runwire 4.1 only after upstream release and exact compatibility evidence. Update minimum optional version only if required. Audit native integration of process cancellation, bounded waits and signal behavior; keep 4.0.1 compatibility if no new API necessary. Explicit upstream gaps linked to Runwire plan; do not add workarounds weakening policy. |
| OM-RW06 | Open | Test fork safety and resource ownership: child-only factory, distinct per-process DBLayer/CacheLayer/Redis/broker clients, no inherited request bindings, process recycle, crash/restart exhaustion, stop while idle/handling, orphan cleanup and repeated runs. Preserve queue reservation, retries, failure store, workflow and after-commit atomic behavior. Use hosted real-child tests and native controls. |
| OM-RW07 | Open | Apply all 13 PHPForge sections and execution checkpoints: remove confirmed duplicate types/methods, maintain cold optional integration, bounded loops/queues/memory and typed failure paths. Review observability and sensitive logging; no new adapter solely for forwarding. Update README, worker docs, configuration and migration; record measured source reduction only. |
| OM-RW08 | Open | Full mandatory QA, Psalm/PHPStan zero actionable findings, security/architecture, review comments, native/managed worker and selected durable broker qualification; test absent Runwire, supported old floor if retained and published 4.1. Foundation consumer integration where relevant. Record exact SHA and CI links; do not claim performance improvement without evidence. |
| OM-RW09 | Open | Final release-ready review and documentation/distribution cleanup; retain tracker until evidence is recorded. Version/release decision only after scope, compatibility and hosted results, no automatic merge/tag/publication. |

## Non-goals and dependency gates

Do not remove NativeWorkerPoolBackend solely because Runwire exists, mandate Runwire for normal message processing, invent a second supervisor, rewrite native broker/serializer/workflow APIs, or change delivery semantics. ProcessRunner parity belongs upstream; if Omnibus needs additional Supervisor APIs, document exact gap and acceptance test on Runwire branch first. Preserve current native APIs and public interfaces unless a deliberate migration is approved. General ecosystem production-remediation candidates are not automatically closed by this plan.

## Evidence log

- OM-RW00: main WorkerPool, NativeWorkerPoolBackend, RunwireWorkerPoolBackend and both lifecycle contracts inspected; existing RunwireWorkerPoolTest, WorkerPoolContractTest and WorkerPoolForkSafetyTest identified. Source-confirmed candidates above are review tasks, not established failures. Plan only; no implementation or CI success claimed.
