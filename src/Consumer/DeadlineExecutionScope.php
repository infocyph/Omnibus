<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Consumer;

use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Integration\Runwire\RunwireBinding;
use Infocyph\Omnibus\Internal\Time;
use Psr\Clock\ClockInterface;

final readonly class DeadlineExecutionScope implements ExecutionScope
{
    /**
     * @throws \InvalidArgumentException When the supplied input violates supported bounds.
     */
    public function __construct(
        private ExecutionScope $inner,
        private ClockInterface $clock,
        private float $timeoutSeconds,
        private ?RunwireBinding $runwire = null,
    ) {
        if (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0) {
            throw new \InvalidArgumentException('Execution timeout must be positive.');
        }
    }

    /**
     * @throws \InvalidArgumentException When the supplied input violates supported bounds.
     * @throws \UnexpectedValueException When the supplied data has an unexpected shape.
     * @throws ExecutionTimedOutAfterExecution When the deadline has expired after execution.
     * @throws \Throwable Propagated from the supplied callback or adapter.
     */
    #[\Override]
    public function run(Envelope $envelope, callable $handler): mixed
    {
        $seconds = $this->timeoutSeconds;
        $hostRemaining = $this->runwire?->remainingSeconds();
        if ($hostRemaining !== null) {
            $seconds = min($seconds, $hostRemaining);
        }
        $deadline = Time::toDate(Time::add(
            Time::fromDate($this->clock->now()),
            max(0.0, $seconds),
        ));
        $token = new CancellationToken(
            $this->clock,
            $deadline,
            fn(): bool => $this->runwire?->isCancellationRequested() ?? false,
        );
        $result = $this->inner->run(
            $envelope->with(new CancellationStamp($token)),
            $handler,
        );
        if ($token->isCancellationRequested()) {
            throw new ExecutionTimedOutAfterExecution($deadline);
        }

        return $result;
    }
}
