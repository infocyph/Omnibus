Queues, retries, and failures
=============================

Delivery lifecycle
------------------

``Sender``, ``Receiver``, and ``Transport`` define the queue boundary.
Receivers reserve messages for a bounded visibility period and return
``Reservation`` objects. Every reservation exposes its logical message ID
separately from the encoded envelope, including when payload decoding fails.
Queue names and logical message IDs are bounded UTF-8 text without ASCII
control characters; malformed text is rejected rather than silently rewritten.
Opaque provider receipt bytes remain unchanged.

``Consumer`` applies this order:

1. reserve a bounded batch;
2. persist a poison or terminal failure;
3. reject terminal work only after persistence succeeds;
4. release retryable work with its retry delay;
5. acknowledge only after the handler and execution scope succeed.

Settlement failures are infrastructure failures. They propagate and are never
reclassified as handler failures. If failure persistence is unavailable, the
reservation remains active and can be reclaimed after visibility expires.

Retry policy
------------

``ExponentialRetryStrategy`` defaults and validation:

.. list-table::
   :header-rows: 1

   * - Option
     - Default
     - Valid values
   * - ``maximumAttempts``
     - ``3``
     - Integer greater than or equal to 1.
   * - ``initialDelaySeconds``
     - ``1.0``
     - Finite float greater than or equal to 0.
   * - ``multiplier``
     - ``2.0``
     - Finite float greater than or equal to 1.
   * - ``maximumDelaySeconds``
     - ``60.0``
     - Finite float greater than or equal to 0.
   * - ``jitterRatio``
     - ``0.0``
     - Float from 0.0 through 1.0.

Failures implementing ``NonRetryableFailure`` bypass remaining retry capacity.
``HandlerNotFound`` and post-handler timeout/lease-loss exceptions are
non-retryable. ``WorkflowCancelled`` is a lifecycle event, not an execution
failure.

Poison payloads
---------------

Malformed JSON, oversized payloads, unknown aliases, and codec failures become
poison reservations. Explicit Runwire host cancellation during decoding is
propagated instead of being treated as poison; reserved work remains recoverable
under the transport's normal visibility or channel lifecycle. The consumer stores the bounded raw payload and decode
error, then rejects it. Poison work is not returned to the ready queue.
Poison and unstamped terminal failure IDs use a direct 1..191-byte identifier
in valid UTF-8 without ASCII controls; unsafe provider receipts become
``receipt-<sha256(queue NUL receipt)>``. Diagnostic reasons replace NUL and invalid UTF-8 bytes with the Unicode replacement
character and retain valid UTF-8 at the byte limit, so malformed exception text
cannot prevent persistence in text-only databases. Raw payload bytes are not
changed. Anonymous exception class labels omit the runtime-specific source path
and suffix; diagnostic class labels also normalize malformed text. Decode and handler failure reasons share
the same 16384-byte bound.

Failure management
------------------

``FailureManager`` retries decoded failures only. It validates an explicit
queue override before acquiring ownership, then acquires a bounded
claim for the failure ID, preventing two operators from sending the same
failure concurrently. If local replay validation fails before invoking the
sender, the claim is released best effort. Once a sender is invoked, an
exception leaves the claim held until expiry because publication may have
occurred. After the sender accepts the message, the record is marked ``sent``
and conditionally removed. A failure to record or remove the accepted retry
raises ``FailureRemovalAfterRetryFailed`` with the accepted envelope. When
``sent`` was persisted, the record remains non-retryable; otherwise the
outcome must be reconciled before reclaiming the expired claim. A raw failure
stays inspectable until its codec is restored; it cannot be retried as an
object. Explicit Runwire cancellation during database failure hydration
propagates rather than appearing as registry drift. If a retry claim was
already acquired before hydration was interrupted, its bounded lease remains
recoverable on expiry; no publication has been attempted by the manager.

Set ``claimLeaseSeconds`` longer than the sender's ordinary maximum latency. As
with queue visibility, reclaiming an expired claim favors crash recovery and
can overlap a worker that exceeded its lease, so downstream message handling
must remain idempotent.

``forget()``, ``flush()``, and ``prune()`` delegate to the selected failure
store. Failure-list limits range from 1 through 1000.

Delivery guarantee
------------------

All durable transports are at-least-once. A crash after a handler side effect
but before acknowledgement can redeliver the message. Protect durable effects
with domain idempotency keys, database uniqueness, transactions, or another
explicit deduplication design.

``size()`` reports currently visible depth. Delayed and actively reserved work
is excluded. A broker adapter may declare this estimate inexact.

The in-memory transport is deterministic process-local infrastructure. It is
not a durable or cross-worker fallback.

See :ref:`complete-sqlite-durable-queue`, :ref:`host-owned-worker-loop`, and
:ref:`failure-inspection-and-replay` for complete operational examples.
