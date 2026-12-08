Testing
=======

Fast application tests
----------------------

Use:

* ``RecordingSender`` to capture dispatched envelopes;
* ``InMemoryTransport`` for reservation lifecycle;
* ``InMemoryFailureStore`` for terminal outcomes;
* a deterministic PSR clock for delay and visibility;
* explicit maps and codecs matching production aliases.

The in-memory transport assigns stable message IDs and attempt stamps, making
tests representative of durable behavior without claiming durability.

Library coverage
----------------

The Omnibus suite covers:

* synchronous results, polymorphic routes, and listener order;
* queued-listener handoff and missing configuration;
* JSON round trips, aliases, malformed structures, depth, stamp, and byte
  limits;
* acknowledgement, retry, terminal failure, poison payload, and settlement
  ambiguity;
* stale receipt rejection and visibility reclaim;
* MySQL, MariaDB, PostgreSQL, SQL Server, and SQLite schema generation;
* live MySQL/MariaDB/PostgreSQL/SQL Server lifecycle when service credentials
  are available;
* multi-connection workflow claim, stale ownership, duplicate terminal, and
  aggregate completion behavior on each live service database;
* writer-affinity behavior with a deliberately lagging DBLayer read database;
  the dedicated ``replica-affinity`` CI job configures this exceptional topology,
  while the check remains opt-in and skips in the normal suite;
* Redis Lua command boundaries and live Redis lifecycle when configured;
* broker capability, malformed delivery, and over-delivery enforcement;
* detached uniqueness, delayed retry lease refresh, overlap, rate limit,
  circuit recovery, and lease loss;
* workflow claim ownership/expiry, handled redelivery reconciliation, bounded
  1/100/101/1000 creation, cancellation races, terminal-state non-regression,
  and idempotent lifecycle events;
* telemetry success and exporter-failure isolation;
* after-commit, after-response, scheduling, and broadcasting boundaries;

* phase-specific Runwire cancellation before handling, during handling, and
  after successful business execution;
* ambiguous unique/failure/workflow sends retaining attempted claims until
  expiry while unattempted workflow claims remain immediately recoverable;
* stale retry/dispatch tokens failing against newer ownership.
* deliberately low DBLayer ``max_params`` coverage for atomic queue
  reservations, workflow claims, and workflow inserts;
* SQLite lock contention proving DBLayer transaction attempts are not
  multiplied, plus receipt-guarded acknowledge and release query retries;
* nested commit/rollback, callback ordering, database/non-database dispatch,
  and post-commit failure behavior;
* native/Runwire WorkerPool parity, child-factory PID ownership, crash reaping
  and explicit no-zombie checks;
* DBLayer construction after fork inside the worker factory;
* core/FPM-compatible Worker execution without constructing Runwire or a pool
  backend, with PCNTL/POSIX absent from Omnibus's production requirements and
  explicit process features guarded at startup.

Commands
--------

.. code-block:: console

   composer ic:tests
   composer ic:ci
   composer benchmark
   composer benchmark:release
   composer benchmark:worker-pool
   composer soak:consumer
   composer soak:durable
   composer soak:worker-pool
   composer soak:workflow

``composer ic:tests`` and ``composer ic:ci`` are supplied by PHPForge and are
the authoritative quality suites.

Both commands include live integration coverage when the matching local service
configuration is present. In an ordinary local shell, MySQL, MariaDB,
PostgreSQL, SQL Server, Redis, Valkey and Memcached cases are registered only
when their required extension and ``IC_*`` service variables are available;
the rest of the suite remains runnable without provisioning every optional
service.

Required CI or release lanes declare an explicit JSON string list in
``INTEGRATION_SERVICES``. A non-empty manifest is strict: every selected SQL
service must have its PDO driver, credentials and a matching test dataset;
selected Redis, Valkey and Memcached services must have their extension and
service configuration. Discovery fails before the suite can silently register
zero cases. An absent, empty or ``[]`` manifest keeps ordinary local discovery
optional. The dedicated replica lane uses the narrower
``["mysql","mariadb","postgres"]`` manifest rather than inheriting the full
release matrix.

Run the full local parity matrix with PHP 8.4, 8.5 or 8.6 and the ``pdo_sqlite``,
``pdo_mysql``, ``pdo_pgsql``, ``pdo_sqlsrv``, ``redis`` and
``memcached`` extensions installed in the PHP runtime executing Composer.
PCNTL/POSIX are needed only for standalone process/signal tests that select
those capabilities; they are not Omnibus core runtime requirements. Starting
Docker services alone does not install extensions into host PHP. Check that runtime
with ``composer ic:doctor``.

For disposable local integration services, start the repository's service
definitions under a separate Compose project:

.. code-block:: console

   docker compose -p omnibus-release-review \
     -f vendor/infocyph/phpforge/resources/services/compose.yml \
     --profile mysql --profile mariadb --profile postgres --profile mssql \
     --profile redis --profile valkey --profile memcached up -d --wait

With the default local service credentials and ports, run the full suite in
the PHP runtime containing those extensions:

.. code-block:: console

   INTEGRATION_SERVICES='["mysql","mariadb","postgres","mssql","sqlite","redis","valkey","memcached"]' \
   IC_SERVICE_DATABASE=phpforge IC_SERVICE_USERNAME=phpforge \
   IC_SERVICE_PASSWORD='Phpforge_123!' \
   IC_MSSQL_USER=sa IC_MSSQL_PASSWORD='Phpforge_123!' \
   IC_REDIS_HOST=127.0.0.1 IC_REDIS_PORT=6379 IC_REDIS_PASSWORD='Phpforge_123!' \
   IC_VALKEY_HOST=127.0.0.1 IC_VALKEY_PORT=6380 IC_VALKEY_PASSWORD='Phpforge_123!' \
   IC_MEMCACHED_HOST=127.0.0.1 IC_MEMCACHED_PORT=11211 \
   composer ic:ci

These credentials are for disposable local test services only. A successful
container run validates that container's PHP runtime and environment; it does
not make the same command pass in an unconfigured host shell.

The remaining local scripts are intentionally package-specific:

* ``composer benchmark`` runs Omnibus's component lifecycle benchmark;
  PHPForge's ``ic:benchmark`` command runs PHPBench subjects instead;
* ``composer benchmark:release`` writes ``build/benchmark-result.json`` using
  PHPForge's representative benchmark schema. It validates a real HTTP host
  response on cold and warmed paths at several concurrency levels, validates an
  expected failure response, and drains a two-connection SQLite durable queue.
  Benchmark smoke results do not establish final release acceptance. The separate
  matched-performance workflow requires seven trials and enforces 2% unbound
  RPM regression, the owner-approved 3% Runwire-bound overhead cap, and unchanged
  correctness, variance, latency, CPU and RSS limits. Hosted results retain their
  explicit shared-infrastructure classification;
* ``composer soak:consumer`` proves that the process-local queue drains without
  progressive memory growth;
* ``composer soak:durable`` proves that alternating SQLite consumers drain the
  durable queue;
* ``composer soak:workflow`` exercises handled reconciliation and workflow
  aggregate invariants repeatedly;
* ``composer benchmark:worker-pool`` attributes direct Worker, native pool and
  explicit Runwire pool overhead, including idle-parent CPU;
* ``composer soak:worker-pool`` extends the clean-recycle sample and checks
  parent-memory growth;
* PHPForge's ``ic:soak:worker`` complements these by monitoring the RSS and
  lifetime of an arbitrary long-running worker command.

CI runs supported PHP versions with lowest and stable dependency resolution,
including UID 6, CacheLayer 4, DBLayer 6, and Runwire 4.1.1; clean production
installation; static analysis; architecture checks; live database/Redis
services; strict integration discovery; representative benchmark artifact
validation; and strict Sphinx documentation. The package-level portable-core
probe is kept separate so it can be executed in a runtime where PCNTL/POSIX are
actually unavailable rather than simulated as missing.

Independent consumer and documentation verification
---------------------------------------------------

The repository's ``examples/standalone-consumer.php`` exercises an in-memory
PSR-14 event, a host-managed worker, and idempotent duplicate business keys.
``examples/runwire-forwarding.php`` checks direct/intermediary/Fiber forwarding
and fresh request lifetimes through a persistent Runwire runtime. CI additionally
installs the production Composer archive in an isolated ``--no-dev`` consumer,
repeats the standalone probe copied into that consumer's ``examples/`` directory,
loads the consumer's fixed autoloader path, and issues an
actual FastCGI request to PHP-FPM using ``examples/fpm-request.php``.
Run a strict Sphinx build with:

.. code-block:: console

   python -m pip install -r docs/requirements.txt
   python -m sphinx -n -W -b html docs build/sphinx

This is distinct from the library's development autoloader and verifies that
unselected integration libraries do not become core Composer requirements.
