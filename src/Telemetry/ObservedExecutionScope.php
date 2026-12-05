<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Telemetry;

use Infocyph\Omnibus\Consumer\ExecutionScope;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Failure\FailureInput;

final readonly class ObservedExecutionScope implements ExecutionScope
{
    public function __construct(
        private ExecutionScope $inner,
        private TelemetrySink $telemetry,
    ) {}

    /**
     * @throws \Throwable
     */
    #[\Override]
    public function run(Envelope $envelope, callable $handler): mixed
    {
        $attributes = ['message' => FailureInput::className($envelope->message::class)];
        $started = hrtime(true);

        try {
            $result = $this->inner->run($envelope, $handler);
        } catch (\Throwable $failure) {
            $this->record('queue.processing.failed', 1, $attributes + [
                'failure' => FailureInput::className($failure::class),
            ]);

            throw $failure;
        } finally {
            $this->record(
                'queue.processing.duration_ms',
                (hrtime(true) - $started) / 1_000_000,
                $attributes,
            );
        }
        $this->record('queue.processing.succeeded', 1, $attributes);

        return $result;
    }

    /** @param array<string, bool|float|int|string> $attributes */
    private function record(string $metric, float|int $value, array $attributes): void
    {
        try {
            $this->telemetry->record($metric, $value, $attributes);
        } catch (\Throwable) {
            // Instrumentation must never replace a handler result or failure.
        }
    }
}
