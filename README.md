# Omnibus

[![Security & Standards](https://github.com/infocyph/Omnibus/actions/workflows/security-standards.yml/badge.svg)](https://github.com/infocyph/Omnibus/actions/workflows/security-standards.yml)
![Packagist Downloads](https://img.shields.io/packagist/dt/infocyph/omnibus?color=green)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](https://opensource.org/licenses/MIT)
![Packagist Version](https://img.shields.io/packagist/v/infocyph/omnibus)
![Packagist PHP Version](https://img.shields.io/packagist/dependency-v/infocyph/omnibus/php)
![GitHub Code Size](https://img.shields.io/github/languages/code-size/infocyph/Omnibus)
[![Documentation](https://img.shields.io/badge/Documentation-Omnibus-blue?logo=readthedocs&logoColor=white)](https://docs.infocyph.com/projects/Omnibus)

A framework-agnostic event bus and reliable message queue for PHP.

Omnibus provides one explicit lifecycle for synchronous commands, PSR-14
events, queued listeners, delayed work, durable consumers, workflows,
scheduling adapters, and broadcasts. It works as a standalone Composer library
and does not require a framework or command package.

## Install

```bash
composer require infocyph/omnibus
```

Requirements:

- 64-bit PHP `^8.4` with `ext-ctype` (required by UID 6)
- `infocyph/uid:^6.0.2`
- `psr/clock:^1.0`
- `psr/event-dispatcher:^1.0`

DBLayer, CacheLayer, Redis/Valkey clients, broker SDKs, Runwire, PCNTL, and POSIX
remain optional capabilities. Ordinary request/FPM, direct dispatch, Consumer,
and single-process Worker paths do not require process extensions. Explicit
Worker signal handling requires `ext-pcntl`; the standalone native and Runwire
WorkerPool backends require the process capabilities they use.

Database integrations support DBLayer 6.x from 6.2. CacheLayer coordination integrations
support CacheLayer 4.x from 4.2. The optional standalone Runwire WorkerPool
backend requires Runwire 4.x from 4.1.1; the host-context-only integration
retains its existing 4.0.1+ API contract.
DBLayer owns database execution, driver behavior, effective bind limits,
transaction retries, and after-commit callback lifecycle. Omnibus owns reservations, workflows,
failure-state transitions, and delivery guarantees. Queue receive and workflow
claim limits remain caller-facing maxima; the adapters may return fewer rows so
one atomic reservation or claim stays within the active connection's bind
budget.

For upgrades from Omnibus 3.x, review the migration guide in the published
[documentation](https://docs.infocyph.com/projects/Omnibus/), especially the
Runwire 4 dependency floor and tightened identifier contracts.

## Features

- **Message bus and routing:** Synchronous commands with returned handler results; asynchronous dispatch of ordinary objects in immutable envelopes; typed lifecycle stamps; explicit class/interface route and handler maps with cached resolution; named transport registry and delayed routing.
- **Handlers and middleware:** Ordered middleware shared by synchronous and queued handlers; delivery metadata, short-circuiting, result transformation and exception propagation.
- **Events and listeners:** PSR-14 synchronous events, configured listener order, stoppable events, queued listeners and explicit listener resolution.
- **Queue transports:** Synchronous, in-memory, optional DBLayer (SQLite, MySQL, MariaDB, PostgreSQL, SQL Server), Redis/Valkey via atomic Lua, and provider-neutral AMQP and SQS adapters; batch receive, delayed delivery/release and depth where supported.
- **Delivery and retry:** Stable logical message IDs, conditional acknowledgement/release/rejection, visibility-expiry recovery where supported, attempt tracking, configurable exponential backoff/jitter, custom retry strategies and non-retryable failures.
- **Serialization:** Versioned JSON envelopes, explicit message/stamp alias registries, custom codecs and bounded callback/binary serialization; payload byte, depth and stamp limits; poison-payload capture.
- **Failure management:** In-memory or DBLayer failure stores; bounded inspection, retry with expiring ownership claims, sent-state reconciliation, removal, pruning and flush.
- **Workflows:** Sequential chains and parallelizable batches, in-memory or DBLayer state stores, bounded dispatch claims, cancellation, completion/failure/finalization events, handled-state reconciliation and atomic queue/workflow settlement when sharing a DBLayer connection.
- **Coordination policies:** Optional CacheLayer-backed queued uniqueness with detached leases, overlap protection, fixed-window rate limiting and circuit breaking, including half-open probe ownership.
- **Consumers and workers:** Bounded consumer tasks, configurable worker prefetch/visibility, idle backoff/jitter, runtime/message/memory recycling, cooperative deadlines and cancellation, heartbeat, graceful stop, optional signal handling and native or Runwire fixed-process pools with bounded restart policies.
- **Deferred dispatch and host integration:** DBLayer after-commit dispatch, host-owned after-response dispatch, optional Runwire runtime/request/coroutine context forwarding, cancellation and portable direct/FPM execution.
- **Scheduling and broadcasting:** Stable-key message factories and host-scheduler dispatch; provider-neutral broadcasts, public/private/presence channels, channel authorization contracts and callback broadcaster adapters.
- **Observability and testing:** Opt-in transport, execution and failure-store telemetry decorators with isolated exporter failures; recording sender, in-memory transport/failure/workflow stores and PSR clock injection for deterministic tests.

Durable delivery is at-least-once, not exactly-once. Broker SDKs and native capabilities (including FIFO, DLQ, TLS and quorum behavior) belong to the selected adapter/provider; Omnibus supplies the integration contracts, not bundled SDK clients. Scheduling and after-response execution require host lifecycle adapters, and after-commit dispatch is not a crash-safe outbox. Memcached can back supported coordination leases, not message queues. NATS and Kafka are future integrations, not current features.

## Quick start

```php
use Infocyph\Omnibus\Envelope\HandledStamp;
use Infocyph\Omnibus\Handler\HandlerInvoker;
use Infocyph\Omnibus\Handler\HandlerMap;
use Infocyph\Omnibus\MessageBus;
use Infocyph\Omnibus\Routing\RouteMap;
use Infocyph\Omnibus\Transport\SyncTransport;
use Infocyph\Omnibus\Transport\TransportRegistry;

$handlers = new HandlerMap([
    CreateInvoice::class => static fn (CreateInvoice $message): string =>
        $invoiceService->create($message),
]);
$invoker = new HandlerInvoker($handlers);

$bus = new MessageBus(
    new RouteMap(),
    new TransportRegistry([
        'sync' => new SyncTransport($invoker),
    ]),
);

$result = $bus->dispatch(new CreateInvoice($accountId));
$invoiceId = $result->last(HandledStamp::class)?->result;
```

At bootstrap, pass a route map like this to `MessageBus` together with a
registered Redis transport to send selected messages asynchronously:

```php
use Infocyph\Omnibus\Routing\Route;
use Infocyph\Omnibus\Routing\RouteMap;

$routes = new RouteMap([
    CreateInvoice::class => new Route(
        transport: 'redis',
        queue: 'billing',
        delaySeconds: 2.0,
    ),
]);
```

## Handler middleware

`HandlerInvoker` applies one ordered, framework-neutral middleware stack to
both synchronous and consumer handling. Middleware can observe
`HandlerContext` delivery metadata, short-circuit handling, transform the
synchronous result, or throw into the consumer's existing retry/failure path.
It does not intercept routing, serialization, transport I/O, PSR events, or
worker process lifecycle. See the handler middleware guide and upgrade notes in the published documentation.

`Consumer::run()` performs one bounded receive call. `Worker` provides the
long-running loop for one process. Hosts may supply a framework-neutral
`WorkerLifecycle` for heartbeat and graceful external-stop policy without
requiring signal delivery for each lifecycle decision. `WorkerOptions`
defaults to signal-free operation; opt into SIGTERM/SIGINT handling explicitly
with `handleSignals: true` when `ext-pcntl` is available. The optional native
`WorkerPool` requires `ext-pcntl` and `ext-posix`. Both pool backends use
per-slot consecutive crash budgets, linear backoff and clean-cycle resets;
pooled workers stop cooperatively even with standalone signal handling disabled.
Runwire 4.1.1+ remains an optional explicitly selected alternative backend; construct PDO,
Redis/Valkey, AMQP, SQS, and other process-bound resources inside its worker
factory after fork. External Supervisor, systemd, Docker, or Kubernetes remains
the preferred production supervisor when available.

The consumer verification guide in the published documentation provides
runnable source, packed-consumer, FPM, and explicit Runwire forwarding probes.

## Host Runwire context

A framework or intermediary library can pass its existing runtime, active
request, and optional coroutine scope into Omnibus. Use `null` for
`$hostScope` when the host has no coroutine scope:

```php
$envelope = $bus->withRunwire(
    runtime: $hostRuntime,
    callback: static fn () => $bus->dispatch(new CreateInvoice($accountId)),
    request: $hostRequest,
    scope: $hostScope,
);
```

`Consumer` and `Worker` expose the same `withRunwire()` entry point. Forward the
same instances through intermediary libraries; each binding is restored when
the callback exits. The host owns request completion, workers, and event loops.
A live coroutine scope and runtime capability enable cooperative waits;
otherwise waits use the synchronous blocking fallback. Ordinary dispatch works
without Runwire. See the published integration guide for shared
DBLayer bindings and the runnable forwarding example.

For a shared bus, the framework may register a provider on its existing binding:

```php
$bus->runwireBinding()->setRunwireContextProvider([
    \Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration::class,
    'current',
]);
```

The provider returns the current native `RunwireExecutionContext` or `null`.
Ordinary `dispatch()` calls then borrow that context, check cancellation and
restore the binding after each operation, including exceptions and overlapping
Fibers. Explicit `withRunwire()` bindings take precedence. Installing this hook
does not bind a runtime globally or start workers; the host owns its contexts.

## Delivery semantics

Durable transports provide at-least-once delivery. Terminal failures are
persisted before rejection, stale receipts cannot settle reclaimed work, and
telemetry failures cannot change queue or handler outcomes. Handlers that
produce durable side effects must remain idempotent.

Workflows use expiring dispatch claims and a durable `handled` reconciliation
state. Queue and workflow settlement can be atomic when DBLayer adapters share
one connection; cross-system compositions remain at-least-once.

## Future integrations

Potential future releases may add optional NATS JetStream and Kafka transports
without changing Omnibus's role as the application-level message bus:

- NATS JetStream through the broker boundary, mapping durable pull consumers,
  ACK/NAK, delayed redelivery, and stable message IDs.
- Kafka through a dedicated partition-aware transport with manual offset
  settlement, consumer-group rebalance handling, partition keys, and durable
  retry topics.
- Additional brokers only where their native delivery guarantees can satisfy
  Omnibus's explicit settlement contract.
- Expanded opt-in infrastructure tests for real MySQL, MariaDB, PostgreSQL,
  and SQL Server replica lag, reconnect, and failover behavior.

These integrations will remain optional and will not add broker clients to the
core runtime dependencies. See the published documentation for the intended future integration boundaries and acceptance criteria.

## Quality checks

```bash
composer ic:tests
composer ic:ci
composer benchmark
composer soak:consumer
composer soak:durable
composer soak:workflow
```

## Security

Do not disclose suspected vulnerabilities in a public issue, discussion or pull request. Follow [SECURITY.md](SECURITY.md) and use [GitHub private vulnerability reporting](https://github.com/infocyph/Omnibus/security/advisories/new).

Omnibus is protected by [PHPForge](https://github.com/infocyph/PHPForge), which provides automated tests, static and taint analysis, dependency auditing, architecture checks and release-readiness gates. Automated controls do not replace responsible disclosure or manual review.

---

<div align="center">
  <sub><strong>Made with ❤️ for the PHP community</strong></sub><br />
  <sub><a href="LICENSE">MIT Licensed</a></sub><br />
  <a href="https://docs.infocyph.com/projects/Omnibus/">Documentation</a> •
  <a href="SECURITY.md">Security</a> •
  <a href="CODE_OF_CONDUCT.md">Code of Conduct</a> •
  <a href="CONTRIBUTING.md">Contributing</a><br />
  <span title="Issue templates" aria-label="Issue templates">🗂️</span>
  <a href="https://github.com/infocyph/Omnibus/issues/new?template=bug_report.yml">Bug</a> •
  <a href="https://github.com/infocyph/Omnibus/issues/new?template=feature_request.yml">Feature</a> •
  <a href="https://github.com/infocyph/Omnibus/issues/new?template=docs_improvement.yml">Documentation</a> •
  <a href="https://github.com/infocyph/Omnibus/issues/new?template=question.yml">Question</a> •
  <a href="https://github.com/infocyph/Omnibus/issues/new?template=ci_failure.yml">CI failure</a><br />
  <span title="Pull request templates" aria-label="Pull request templates">🔀</span>
  <a href="https://github.com/infocyph/Omnibus/compare/main...HEAD?quick_pull=1&amp;template=PULL_REQUEST_TEMPLATE.md">General</a> •
  <a href="https://github.com/infocyph/Omnibus/compare/main...HEAD?quick_pull=1&amp;template=bug_fix.md">Bug fix</a> •
  <a href="https://github.com/infocyph/Omnibus/compare/main...HEAD?quick_pull=1&amp;template=feature.md">Feature</a> •
  <a href="https://github.com/infocyph/Omnibus/compare/main...HEAD?quick_pull=1&amp;template=refactor.md">Refactor</a> •
  <a href="https://github.com/infocyph/Omnibus/compare/main...HEAD?quick_pull=1&amp;template=performance.md">Performance</a> •
  <a href="https://github.com/infocyph/Omnibus/compare/main...HEAD?quick_pull=1&amp;template=security_reliability.md">Security &amp; reliability</a> •
  <a href="https://github.com/infocyph/Omnibus/compare/main...HEAD?quick_pull=1&amp;template=documentation.md">Documentation</a> •
  <a href="https://github.com/infocyph/Omnibus/compare/main...HEAD?quick_pull=1&amp;template=maintenance.md">Maintenance</a>
</div>
