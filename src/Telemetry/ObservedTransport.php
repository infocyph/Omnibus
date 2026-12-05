<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Telemetry;

use Infocyph\Omnibus\Envelope\EnqueuedAtStamp;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Internal\Time;
use Infocyph\Omnibus\Transport\Reservation;
use Infocyph\Omnibus\Transport\Transport;
use Infocyph\Omnibus\Workflow\AtomicWorkflowTransport;
use Infocyph\Omnibus\Workflow\WorkflowStore;
use Infocyph\Omnibus\Workflow\WorkflowTransition;
use Psr\Clock\ClockInterface;

final readonly class ObservedTransport implements AtomicWorkflowTransport, Transport
{
    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private Transport $inner,
        private TelemetrySink $telemetry,
        private ClockInterface $clock,
        private string $transport,
    ) {
        if ($transport === '') {
            throw new \InvalidArgumentException('Observed transport name cannot be empty.');
        }
    }

    #[\Override]
    public function acknowledge(Reservation $reservation): void
    {
        $this->inner->acknowledge($reservation);
        $this->record('queue.acknowledged', 1, $this->attributes($reservation->queue));
    }

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function acknowledgeWorkflow(
        Reservation $reservation,
        WorkflowStore $store,
    ): WorkflowTransition {
        if (!$this->inner instanceof AtomicWorkflowTransport) {
            throw new \LogicException('The observed transport does not support atomic workflow settlement.');
        }

        $transition = $this->inner->acknowledgeWorkflow($reservation, $store);
        $this->record('queue.acknowledged', 1, $this->attributes($reservation->queue));

        return $transition;
    }

    #[\Override]
    public function receive(string $queue, int $limit = 1, float $visibilitySeconds = 60.0): iterable
    {
        $started = hrtime(true);
        $received = $this->inner->receive($queue, $limit, $visibilitySeconds);
        $reservations = is_array($received) && array_is_list($received) ? $received : [...$received];
        $attributes = $this->attributes($queue);
        $this->record(
            'queue.receive.duration_ms',
            (hrtime(true) - $started) / 1_000_000,
            $attributes,
        );
        $this->record('queue.received', count($reservations), $attributes);
        $now = $reservations === [] ? null : $this->microseconds();
        foreach ($reservations as $reservation) {
            $this->record(
                'queue.attempt',
                $reservation->attempt,
                $attributes,
            );
            if ($now === null || $reservation->decodingFailure() !== null) {
                continue;
            }
            $enqueued = $reservation->envelope()->last(EnqueuedAtStamp::class);
            if ($enqueued instanceof EnqueuedAtStamp) {
                $this->record(
                    'queue.age_ms',
                    max(0, $now - $enqueued->microseconds) / 1_000,
                    $attributes,
                );
            }
        }

        return $reservations;
    }

    #[\Override]
    public function reject(Reservation $reservation): void
    {
        $this->inner->reject($reservation);
        $this->record('queue.rejected', 1, $this->attributes($reservation->queue));
    }

    #[\Override]
    public function release(Reservation $reservation, float $delaySeconds = 0.0): void
    {
        $this->inner->release($reservation, $delaySeconds);
        $attributes = $this->attributes($reservation->queue);
        $this->record('queue.released', 1, $attributes);
        $this->record('queue.retry_delay_ms', $delaySeconds * 1_000.0, $attributes);
    }

    /**
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function send(Envelope $envelope, string $queue): Envelope
    {
        if (!$envelope->last(EnqueuedAtStamp::class) instanceof EnqueuedAtStamp) {
            $now = $this->microseconds();
            if ($now !== null) {
                $envelope = $envelope->with(new EnqueuedAtStamp($now));
            }
        }
        $started = hrtime(true);
        $sent = $this->inner->send($envelope, $queue);
        $attributes = $this->attributes($queue);
        $this->record(
            'queue.enqueue.duration_ms',
            (hrtime(true) - $started) / 1_000_000,
            $attributes,
        );
        $this->record('queue.enqueued', 1, $attributes);

        return $sent;
    }

    #[\Override]
    public function size(string $queue): int
    {
        $depth = $this->inner->size($queue);
        $this->record('queue.depth', $depth, $this->attributes($queue));

        return $depth;
    }

    #[\Override]
    public function supportsWorkflowStore(WorkflowStore $store): bool
    {
        return $this->inner instanceof AtomicWorkflowTransport
            && $this->inner->supportsWorkflowStore($store);
    }

    /** @return array{transport:string,queue:string} */
    private function attributes(string $queue): array
    {
        return ['transport' => $this->transport, 'queue' => $queue];
    }

    private function microseconds(): ?int
    {
        try {
            return Time::fromDate($this->clock->now());
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, bool|float|int|string> $attributes */
    private function record(string $metric, float|int $value, array $attributes): void
    {
        try {
            $this->telemetry->record($metric, $value, $attributes);
        } catch (\Throwable) {
            // Telemetry is observational and must not alter message settlement.
        }
    }
}
