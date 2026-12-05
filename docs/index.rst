Omnibus documentation
=====================

Omnibus is a framework-agnostic event bus and reliable message queue for PHP
8.4 and newer. It can be required and operated directly in any application; no
framework or command package is needed. Optional integrations target DBLayer
6.2+, CacheLayer 4.2+ and Runwire 4.0.1+ within their supported major versions.

The same explicit message lifecycle covers synchronous commands, PSR-14 events,
queued listeners, delayed work, durable consumers, workflows, scheduling
adapters, and provider-neutral broadcasts.

Features
--------

* **Message bus and routing:** Synchronous commands with returned handler results; asynchronous dispatch of ordinary objects in immutable envelopes; typed lifecycle stamps; explicit class/interface route and handler maps with cached resolution; named transport registry and delayed routing. See :doc:`messages`.
* **Handlers and middleware:** Ordered middleware shared by synchronous and queued handlers; delivery metadata, short-circuiting, result transformation and exception propagation. See :doc:`handler-middleware`.
* **Events and listeners:** PSR-14 synchronous events, configured listener order, stoppable events, queued listeners and explicit listener resolution. See :doc:`events`.
* **Queue transports:** Synchronous, in-memory, optional DBLayer (SQLite, MySQL, MariaDB, PostgreSQL, SQL Server), Redis/Valkey via atomic Lua, and provider-neutral AMQP and SQS adapters; batch receive, delayed delivery/release and depth where supported. See :doc:`backends`.
* **Delivery and retry:** Stable logical message IDs, conditional acknowledgement/release/rejection, visibility-expiry recovery where supported, attempt tracking, configurable exponential backoff/jitter, custom retry strategies and non-retryable failures. See :doc:`queues`.
* **Serialization:** Versioned JSON envelopes, explicit message/stamp alias registries, custom codecs and bounded callback/binary serialization; payload byte, depth and stamp limits; poison-payload capture. See :doc:`serialization`.
* **Failure management:** In-memory or DBLayer failure stores; bounded inspection, retry with expiring ownership claims, sent-state reconciliation, removal, pruning and flush. See :doc:`queues`.
* **Workflows:** Sequential chains and parallelizable batches, in-memory or DBLayer state stores, bounded dispatch claims, cancellation, completion/failure/finalization events, handled-state reconciliation and atomic queue/workflow settlement when sharing a DBLayer connection. See :doc:`workflows`.
* **Coordination policies:** Optional CacheLayer-backed queued uniqueness with detached leases, overlap protection, fixed-window rate limiting and circuit breaking, including half-open probe ownership. See :doc:`policies`.
* **Consumers and workers:** Bounded consumer tasks, configurable worker prefetch/visibility, idle backoff/jitter, runtime/message/memory recycling, cooperative deadlines and cancellation, heartbeat, graceful stop, optional signal handling and native or Runwire fixed-process pools with bounded restart policies. See :doc:`operations`.
* **Deferred dispatch and host integration:** DBLayer after-commit dispatch, host-owned after-response dispatch, optional Runwire runtime/request/coroutine context forwarding, cancellation and portable direct/FPM execution. See :doc:`integration`.
* **Scheduling and broadcasting:** Stable-key message factories and host-scheduler dispatch; provider-neutral broadcasts, public/private/presence channels, channel authorization contracts and callback broadcaster adapters. See :doc:`scheduling-and-broadcasting`.
* **Observability and testing:** Opt-in transport, execution and failure-store telemetry decorators with isolated exporter failures; recording sender, in-memory transport/failure/workflow stores and PSR clock injection for deterministic tests. See :doc:`testing`.

Durable delivery is at-least-once, not exactly-once. Broker SDKs and native capabilities (including FIFO, DLQ, TLS and quorum behavior) belong to the selected adapter/provider; Omnibus supplies the integration contracts, not bundled SDK clients. Scheduling and after-response execution require host lifecycle adapters, and after-commit dispatch is not a crash-safe outbox. Memcached can back supported coordination leases, not message queues. NATS and Kafka are future integrations, not current features.

.. toctree::
   :maxdepth: 2
   :caption: Guide

   getting-started
   recipes
   architecture
   messages
   handler-middleware
   events
   queues
   backends
   serialization
   policies
   workflows
   scheduling-and-broadcasting
   operations
   integration
   consumer-validation
   upgrading
   future-integrations
   testing
   performance

Guarantee summary
-----------------

* Dispatch resolves only the selected route and transport.
* Durable transports provide at-least-once delivery.
* Settlement is conditional, so stale reservations cannot settle reclaimed
  work.
* Terminal failures are persisted before destructive rejection.
* Unknown or malformed payloads never instantiate payload-selected PHP classes.
* Optional DBLayer, CacheLayer, Redis, AMQP, SQS, broadcasting, workflow, and
  telemetry paths initialize only when applications construct them.
* Telemetry failures never alter enqueue, settlement, persistence, or handler
  outcomes.

Omnibus does not claim exactly-once side effects. Handlers that mutate durable
state must be idempotent.
