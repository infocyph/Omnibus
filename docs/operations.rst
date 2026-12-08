Consumer operations and telemetry
=================================

Omnibus 2.6 durable-storage cutover
-----------------------------------

Do not leave Omnibus 2.5 readers running against shared DB queue, workflow or
failure storage once 2.6 writers start. The new payload wrapper is unreadable
by 2.5 and can cause old workers to classify valid messages as poison.
Pause producers, gracefully stop workers, workflow dispatchers and failure-retry
processes, and upgrade every storage participant before resuming. Existing
legacy rows remain readable by 2.6.

After wrapped rows have been written, a code-only rollback to 2.5 is unsafe.
Follow the coordinated cutover and data recovery requirements in
:doc:`upgrading` before attempting rollback.

Consumer and worker lifecycle
-----------------------------

``ConsumerTask`` accepts one immutable ``ConsumeRequest`` and performs one
bounded consumer call. ``Consumer::run()`` remains the smallest execution
primitive and never creates concurrency itself.

``Worker`` adds a long-running loop around one ``Consumer``. ``WorkerOptions``
controls queue, prefetch, visibility, idle backoff and jitter, optional
message/runtime/absolute-memory/memory-growth recycling limits, and optional
graceful SIGTERM/SIGINT handling. Signal handling is disabled by default in
3.0 so an ordinary Worker remains portable. Prefetch and concurrency are independent: prefetch
bounds one receive call; concurrency is the number of worker processes.

Hosts may pass an optional ``WorkerLifecycle`` runtime integration to
``Worker``. It provides heartbeat and external graceful-stop polling without
depending on signal delivery for those lifecycle decisions. PCNTL and POSIX are
not package-level requirements in 3.0:

.. code-block:: php

    use Infocyph\Omnibus\Consumer\Worker;
    use Infocyph\Omnibus\Consumer\WorkerLifecycle;

    final readonly class HostWorkerLifecycle implements WorkerLifecycle
    {
        public function heartbeat(): void
        {
            // Refresh the host-owned liveness record.
        }

        public function stopRequested(): bool
        {
            return externalStopOrReloadRequested();
        }
    }

    $worker = new Worker(
        consumer: $consumer,
        lifecycle: new HostWorkerLifecycle(),
    );
    $worker->run();

The worker heartbeats at startup, after each completed consumer iteration, and
after idle sleep. It polls external stop state before the first receive and
after each batch. Lifecycle exceptions propagate to the host; Omnibus does not
guess whether losing a control backend should fail open. ``stopRequested()`` is
cooperative: it stops at the next safe loop boundary and never interrupts a
handler already executing. Long-running handlers that need mid-execution
cancellation must use their own cooperative cancellation mechanism.

Signals and ``WorkerLifecycle`` may be used together. Lifecycle integration
works with the default ``WorkerOptions::handleSignals=false``. Set
``handleSignals: true`` only when the process should install SIGTERM/SIGINT
handlers; Omnibus then requires PCNTL and fails at startup with an actionable
error when it is unavailable. ``WorkerOptions`` remains value/configuration
policy and does not contain the lifecycle object.

``WorkerPool`` is an optional fixed-process supervisor. Its native Unix/Linux
backend requires ``ext-pcntl`` and ``ext-posix`` when selected and remains
usable without Runwire. Runwire 4.x from 4.1.1 is an optional alternative
standalone backend and must be selected explicitly; ordinary FPM/request,
Consumer, and single-process Worker usage does not construct either pool
backend. The pool keeps the configured concurrency
stable, replaces cleanly recycled workers, and respawns crashed workers with a
bounded linear backoff. Exhausting the crash restart budget fails the pool and
signals the remaining children to stop. Parent signal handlers are scoped to
``WorkerPool::run()`` and restored before it returns or rethrows.

Both backends maintain independent consecutive crash budgets for stable slots.
Each crash reserves one restart and waits the initial delay multiplied by the
consecutive attempt, up to the configured maximum restart count. Clean worker
completion resets only that slot's budget. Readiness alone does not reset it.
The managed backend uses Runwire's native typed policy and fatal exhaustion
metadata; the public pool exception remains a RuntimeException. While a restart
is pending, the parent continues lifecycle polling and child reaping; stopping
cancels pending restarts and drains the remaining children. Parent heartbeat
polling ends at shutdown, rather than reporting misleading child activity.
The native backend retains its historical clean SIGTERM exit classification;
Runwire distinguishes explicit planned recycling from unplanned termination.
External signals are not a portable way to request a clean recycle.

The worker factory is invoked only after child process creation. With the native
backend that means after ``fork()``; the Runwire backend provides the same
child-owned factory contract through its worker-group callback. Create
PDO/DBLayer, Redis/Valkey, Memcached, AMQP, SQS, HTTP connection pools,
process-scoped telemetry exporters, mutable file descriptors and other
process-bound resources inside that factory.
Do not capture or initialize live network/database resources in the parent and
then fork them into workers. The child also resets the pool's inherited signal
handlers before constructing the worker, so worker-level signal policy starts
from a clean process state.
Do not construct those resources in the pool parent and then reuse inherited
handles in children. Omnibus tests record parent/factory/handler PIDs and build
DBLayer connections inside the child factory to enforce this ownership model.
Both backends reap only their own child PIDs; unrelated child exit statuses
remain owned by the host. However, both standalone supervisors temporarily
own process-wide signal handlers. Do not run them concurrently with another
signal owner or a host reaper that consumes their supervised child statuses.
Host-context Runwire composition is a separate integration boundary.

A host-owned parent ``WorkerLifecycle`` may be passed to ``WorkerPool`` for
heartbeat and cooperative stop policy. Process-bound child lifecycle/resources
still belong inside the worker factory. Parent heartbeat callbacks are lease
polling, not child request counters. Exceptions from parent lifecycle callbacks
request drain and preserve the original failure. ``WorkerPool`` remains a Unix process
feature and does not emulate a Windows process pool.

Example::

    use Infocyph\Omnibus\Consumer\Worker;
    use Infocyph\Omnibus\Consumer\WorkerOptions;
    use Infocyph\Omnibus\Consumer\WorkerPool;

    $pool = new WorkerPool(
        workerFactory: static function (int $slot): Worker {
            // Build DBLayer/Redis/AMQP/SQS connections here, after fork.
            $consumer = buildConsumerForProcess($slot);

            return new Worker($consumer, new WorkerOptions(
                queue: 'default',
                prefetch: 1,
                visibilitySeconds: 60,
                maxMessages: 10_000,
                maxRuntimeSeconds: 3600,
                memoryLimitBytes: 256 * 1024 * 1024,
                maxMemoryGrowthBytes: 64 * 1024 * 1024,
            ));
        },
        concurrency: 4,
        maximumRestarts: 5,
        restartBackoffSeconds: 0.25,
        shutdownGraceSeconds: 30,
    );

    $pool->run();

``maxMessages``, ``maxRuntimeSeconds``, ``memoryLimitBytes`` and
``maxMemoryGrowthBytes`` are per-worker recycling limits. The absolute memory
limit protects the process ceiling; the growth limit detects a worker that
keeps accumulating memory relative to its post-bootstrap baseline. When a
pooled worker exits cleanly because one of these limits is reached, the pool
starts a fresh child for that slot. Use ``Worker`` directly when the process
itself should terminate instead of being recycled by an in-process pool.

Pool-owned SIGTERM/SIGINT handling requests cooperative stop independently of
``WorkerOptions::handleSignals`` (which still defaults to false for standalone
workers). The current bounded consumer receive batch may finish and settle; the
worker stops before the next receive. The parent waits through
``shutdownGraceSeconds``, then escalates remaining children to SIGKILL and uses
bounded reaping. Native force cleanup has a one-second post-escalation bound;
Runwire uses its documented supervisor shutdown fallback. Unreaped children
are reported as failure, not successful shutdown. Blocking parent callbacks
or uninterruptible kernel tasks cannot be preempted by a PHP timer. The default
grace period is 30 seconds.

Runwire selection is explicit: construct ``RunwireWorkerPoolBackend`` and pass
it as ``backend`` when its supervisor semantics are desired. Installing Runwire
does not switch the pool automatically. The default remains
``NativeWorkerPoolBackend``.

External Supervisor, systemd, Docker, Kubernetes or another process manager is
still the preferred production supervisor when available. In that deployment,
run one ``Worker`` per managed process and let the external supervisor own
process count, restart policy, graceful-stop timeout, and hard termination.
``WorkerPool`` exists for standalone PHP runtimes that need built-in fixed
parallelism without another service.

The in-memory transport is process-local and therefore does not become shared
by using ``WorkerPool``. Parallel workers require a durable/shared transport
such as DBLayer, Redis/Valkey, AMQP or SQS.

DBLayer integrations are tested against DBLayer 6.x. MySQL, MariaDB,
PostgreSQL, SQLite and Microsoft SQL Server use their own DBLayer driver paths;
Omnibus keeps vendor-specific claim/locking syntax inside the DBLayer adapter
rather than exposing database knobs through the worker API. SQLite parallel
consumers rely on DBLayer-owned transaction semantics and writer acquisition;
queue claim and atomic workflow-settlement transactions use DBLayer retries to
absorb short writer contention. Keep these transactions short and keep handler
execution outside reservation transactions.

DBLayer is the sole owner of database transaction replay. Omnibus does not wrap
its bounded transaction attempts in a second retry loop. The isolated
acknowledge/reject and release statements retain query-level retry because their
receipt predicates make replay conditional: once ownership changes, the same
receipt cannot settle the row again. Receive and workflow claim limits may be
capped below the requested maximum to keep selection plus ownership update
atomic under DBLayer's effective bind limit.

Set visibility longer than ordinary handler execution. The cooperative
``DeadlineExecutionScope`` adds ``CancellationStamp`` and checks the deadline
after execution, but cannot interrupt blocking PHP code. ``Worker`` itself
remains cooperative; hard termination belongs to ``WorkerPool`` or the external
process supervisor.

After-response dispatch
-----------------------

``AfterResponseDispatcher`` passes a callback to ``AfterResponseRuntime``. A web
application can adapt its active server/runtime. CLI consumers do not construct
this object and pay no web-runtime initialization cost.

Telemetry
---------

Telemetry is decorator based:

.. list-table::
   :header-rows: 1

   * - Decorator
     - Measurements
   * - ``ObservedTransport``
     - Enqueue/receive duration, counts, attempts, wait/age, retry delay,
       settlement, and depth.
   * - ``ObservedExecutionScope``
     - Handler duration and success/failure.
   * - ``ObservedFailureStore``
     - Terminal failure count and class.

Each observation calls ``TelemetrySink::record()`` with scalar attributes.
An unavailable or invalid observation clock omits enqueue timestamps and queue-age
samples without preventing publication or settlement. The underlying transport's
own clock and errors remain authoritative.

Exporter failures are swallowed by the decorators: observability cannot turn a
successful enqueue or settlement into an apparent failure, prevent failure
persistence, or mask the original handler exception.

Do not use message IDs, user IDs, or other unbounded values as metric labels.
DBLayer and Redis report exact visible depth. SQS and some AMQP providers may
report approximate depth; inspect ``BrokerCapabilities::exactSize``.

Failure-store operation
-----------------------

Monitor terminal failure count, oldest failure age, visible queue depth,
attempt distribution, and handler duration. Define retention and pruning in the
application. Back up the durable failure table according to its operational
value and payload sensitivity.
``FailureStore::prune()`` removes only old unclaimed ``failed`` records:
active ``retrying`` claims and ``sent`` records awaiting conditional removal
are retained even if older than the retention cutoff. Do not use ``clear()``
as a scheduled pruning shortcut: it bypasses that ownership protection.
Reconcile stranded ``sent`` records with downstream delivery before an
operator explicitly removes them.

See :ref:`host-owned-worker-loop`, :ref:`failure-inspection-and-replay`, and
:ref:`telemetry-decorators` for complete runtime compositions.

Workflow recovery
-----------------

Do not edit workflow rows while workers run. Expired queue reservations are
reclaimed by normal receive; expired ``dispatching`` claims are reclaimed by
``dispatchPending()``. A ``handled`` item means business code already returned:
restore the queue/store dependency and reconcile settlement without replaying
the handler. Inspect terminal ``failed`` workflows and choose a domain recovery
operation. Generic failure retry refuses chain and batch stamps because a blind
resend could violate the aggregate. Operators must use ``FailureManager``
rather than sending a failure envelope directly. The manager atomically claims
a failure before decoding and sending it. A concurrent retry of the same ID
fails with ``FailureRetryClaimUnavailable``. Failed validation or sending
releases the claim, an abandoned claim becomes available after its lease
expires, and a successful send moves the record to ``sent`` before conditional
removal. A ``sent`` record is never automatically reclaimed, so a removal
failure cannot silently send the message again.

If initial workflow dispatch raises ``WorkflowDispatchFailed``, retain its
``workflowId`` and call ``dispatchPending()`` after the sender recovers. If
settlement raises ``WorkflowPostSettlementFailure``, do not replay the current
handler: its reservation and item are already settled. Recover
``dispatch-next`` by calling ``dispatchPending()`` for the reported workflow.
Poison workflow payloads are correlated through durable message-ID metadata;
inspect the raw failure and recover the terminal workflow as domain policy
requires without attempting to decode stale workflow stamps.

Lease, cancellation, and ambiguous delivery
-------------------------------------------

Omnibus is at-least-once. Size leases from measured work rather than an
average handler time:

* queue visibility should exceed the slowest supported handler plus
  settlement/cleanup time and scheduling jitter;
* overlap leases should exceed the longest supported handler plus cleanup
  margin. The built-in overlap scope verifies ownership after execution but
  does not run a library-owned renewal loop;
* detached uniqueness leases should cover the period in which a broker send
  can be ambiguous; and
* workflow/failure retry claim leases should cover one send attempt plus its
  durable settlement.

A practical initial budget is ``p99 handler + p99 settlement + 2 * jitter``.
For serial consumers, the last prefetched reservation can wait roughly
``prefetch * p99 handler`` before it starts, so keep that comfortably below
visibility or reduce prefetch. Validate these numbers with the real workload.

Cancellation is phase-specific. Before business execution, Runwire
cancellation stops admission and leaves the reservation recoverable through
its visibility timeout. Once the handler returns successfully, Omnibus uses a
worker-owned Runwire cleanup request with a five-second deadline to finish
acknowledgement/lease settlement. The original host request remains cancelled;
it is checked again immediately after settlement so no next prefetched message
starts under that cancelled request.

A send exception is an ambiguous result: the broker may already have accepted
the message. Omnibus therefore retains the attempted detached-uniqueness,
workflow-dispatch, or failed-message retry claim until its TTL expires.
Unattempted workflow claims are released immediately. This prevents immediate
duplicate publication while preserving eventual retry.

Use stable message/workflow IDs and idempotent handlers. Reconcile from the
durable failure/workflow state before manually retrying uncertain sends.
Stale claim tokens cannot settle newer ownership. Workflow lifecycle events
and telemetry exporters are best-effort diagnostics, not authoritative state,
and should never include payloads, secrets, or unbounded tenant identifiers.

Deferred callback lifetime
--------------------------

After-commit callbacks execute in the request that performs the commit when
that request is still active. After-response callbacks do not capture a
Runwire context themselves; they use whichever host context is active when
the host invokes the deferred callback. Queue consumers must be entered with a
fresh host job/request context rather than reusing the originating request.
