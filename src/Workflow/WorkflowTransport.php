<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Workflow;

use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Transport\Reservation;
use Infocyph\Omnibus\Transport\Transport;

final readonly class WorkflowTransport implements Transport
{
    public function __construct(
        private Transport $inner,
        private WorkflowCoordinator $workflows,
    ) {}

    /**
     * @throws WorkflowInconsistentDelivery
     * @throws WorkflowPostSettlementFailure
     * @throws \Throwable
     */
    #[\Override]
    public function acknowledge(Reservation $reservation): void
    {
        if ($reservation->decodingFailure() !== null) {
            $this->inner->acknowledge($reservation);

            return;
        }

        $this->workflows->settle($this->inner, $reservation);
    }

    #[\Override]
    public function receive(string $queue, int $limit = 1, float $visibilitySeconds = 60.0): iterable
    {
        return $this->inner->receive($queue, $limit, $visibilitySeconds);
    }

    #[\Override]
    public function reject(Reservation $reservation): void
    {
        $this->inner->reject($reservation);
    }

    #[\Override]
    public function release(Reservation $reservation, float $delaySeconds = 0.0): void
    {
        $this->inner->release($reservation, $delaySeconds);
    }

    #[\Override]
    public function send(Envelope $envelope, string $queue): Envelope
    {
        return $this->inner->send($envelope, $queue);
    }

    #[\Override]
    public function size(string $queue): int
    {
        return $this->inner->size($queue);
    }
}
