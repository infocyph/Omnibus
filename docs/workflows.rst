Chains, batches, and reconciliation
===================================

``WorkflowCoordinator`` accepts message objects or envelopes, never closures.
Every durable workflow message needs an explicit serializer codec. Chains and
batches contain between 1 and 1000 items; collection stops and throws when an
iterable yields item 1001. The database store serializes and inserts at most
100 items per chunk (or fewer under the effective bind budget), while all
chunks and the workflow header remain in one transaction. Durable claims and
message-ID lookups reject a payload whose logical message ID differs from the
persisted identity or lacks a workflow stamp; a failed claim rolls back.

Item lifecycle
--------------

Workflow item state has one meaning at each boundary:

``pending``
   Eligible for a dispatch claim.
``dispatching``
   Owned by a coordinator claim; send is not yet confirmed.
``dispatched``
   Accepted by the sender and eligible for handler execution.
``handled``
   The handler returned successfully, but queue settlement and workflow
   finalization are not both confirmed.
``succeeded``
   Settlement and the workflow transition are complete.
``failed``
   A terminal handler or policy failure was recorded.
``cancelled``
   The item must not execute.

``WorkflowExecutionScope`` performs the item-aware execution check. It executes
only ``dispatched`` items and marks them ``handled`` after the handler returns.
Redelivered ``handled``, ``succeeded``, ``failed``, or ``cancelled`` items skip
business code. A delivery for ``pending`` or ``dispatching`` may arrive before
publication confirmation or after an uncertain claim has expired. If its stable
message and workflow identity match a stored item, ``WorkflowDispatchUnconfirmed``
propagates without handler execution, failure persistence, release, or rejection.
The worker supervisor must recover the reservation through provider visibility
expiry or connection recovery after dispatch confirmation is reconciled. An
unmatched identity remains ``WorkflowInconsistentDelivery``.

Dispatch claims
---------------

The store atomically changes eligible items from ``pending`` to
``dispatching`` and returns a token and expiry. A successful send confirms that
token and changes the item to ``dispatched``. A send error retains the attempted
claim until expiry and releases every unattempted claim from the same chunk to
``pending``. Earlier
successfully confirmed items remain ``dispatched``. Stale tokens cannot confirm
or release a newer claim, and expired claims can be reclaimed. A chain claims
one item; a batch is dispatched in bounded chunks of 100 until all of its
maximum 1000 items are sent. ``WorkflowDispatchFailed`` exposes the durable
workflow ID when initial sending fails, so recovery can call
``dispatchPending()`` without recreating the workflow.

Settlement boundary
-------------------

Compose the execution scope, transport, and failure store together:

.. code-block:: php

   $scope = new WorkflowExecutionScope($innerScope, $workflowStore);
   $transport = new WorkflowTransport($innerTransport, $coordinator);
   $failures = new WorkflowFailureStore($innerFailureStore, $coordinator);

Successful handling persists ``handled`` before acknowledgement.
``WorkflowTransport`` then acknowledges and finalizes ``handled`` to
``succeeded``. This ordering makes an ambiguous acknowledgement recoverable:
if the provider did not accept the acknowledgement, a redelivery skips business
code and retries settlement. If the provider accepted it but the response was
lost (or finalization subsequently failed), there may be no redelivery. Only
after independently confirming that acknowledgement succeeded, recover the
persisted handled envelope and call ``WorkflowCoordinator::succeed($envelope)``.
This idempotently finalizes the item and advances the workflow without invoking
the handler or repeating the provider acknowledgement. A queue size or an empty
receive alone does not establish that a specific receipt was acknowledged.

When ``DBLayerTransport`` and ``DBLayerWorkflowStore`` share the exact DBLayer
connection, acknowledgement plus workflow finalization runs in one database
transaction. With Redis, AMQP, or SQS and a database workflow store, no
cross-system transaction exists. The ``handled`` marker narrows that unavoidable
at-least-once boundary; Omnibus does not claim exactly-once processing.

Settlement refuses ``pending``, ``dispatching``, and ``dispatched`` items before
acknowledgement. Terminal ``succeeded``, ``failed``, and ``cancelled`` deliveries
are duplicate queue cleanup only. Transparent uniqueness and telemetry
decorators preserve DBLayer's atomic workflow settlement capability.

Chains, batches, and cancellation
---------------------------------

A chain claims only its next item. Success exposes the following item. Terminal
failure marks the chain failed and cancels later pending items. A batch allows
unrelated already-dispatched items to finish after another item fails. Batch
cancellation changes pending items to ``cancelled``; the execution scope also
prevents a cancelled delivered item from running.

Cancellation is cooperative: observing it before handler start prevents
execution, but it neither preempts nor rolls back business work already
running. If cancellation wins while a handler is running, the successful
handler return observes the terminal state and is not classified as a retryable
handler failure.

Stores return ``WorkflowTransition`` facts describing which boundary was
crossed now. These facts drive ``ChainCompleted``, ``ChainFailed``,
``BatchCompleted``, ``BatchFailed``, ``BatchFinalized``, and
``WorkflowCancelled`` once. Conditional item transitions and aggregate locking
prevent terminal regression and counters exceeding the total.

Lifecycle listeners are best effort after the durable transition. Listener
failure never replays a completed handler; applications needing guaranteed
notification should dispatch a dedicated durable message. A failure while
dispatching the next chain item is instead reported as non-retryable
``WorkflowPostSettlementFailure``: the current item is already settled and the
pending next item is recovered with ``dispatchPending()``.

Recovery
--------

After a coordinator crash, wait for dispatch claims to expire and call
``dispatchPending($workflowId)``. After an ambiguous queue settlement, redeliver
or reconcile a confirmed acknowledgement with ``WorkflowCoordinator::succeed()``
as described above.
Generic ``FailureManager::retry()`` refuses ``ChainStamp`` and ``BatchStamp``;
workflow recovery must preserve store state and claim semantics.

Workflow items receive a stable ``MessageIdStamp`` before persistence and reuse
it after claim expiry or ambiguous sending. Durable transports expose the same
ID outside the encoded envelope, allowing a poison payload to be stored raw and
correlated to its workflow item without decoding workflow stamps.

See :ref:`durable-chains-and-batches` for a complete durable composition.
