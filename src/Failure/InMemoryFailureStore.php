<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Failure;

use Infocyph\Omnibus\Clock\SystemClock;
use Infocyph\Omnibus\Internal\Time;
use Infocyph\UID\ULID;
use Psr\Clock\ClockInterface;

final class InMemoryFailureStore implements FailureStore
{
    /** @var array<string, FailedMessage> */
    private array $failures = [];

    /** @var array<string, array{status: 'failed'|'retrying'|'sent', token: string|null, until: int|null}> */
    private array $retryStates = [];

    public function __construct(private readonly ClockInterface $clock = new SystemClock()) {}

    #[\Override]
    public function add(FailedMessage $failure): void
    {
        $existing = $this->failures[$failure->id] ?? null;
        if (
            $existing instanceof FailedMessage
            && (
                $failure->attempt < $existing->attempt
                || (
                    $failure->attempt === $existing->attempt
                    && $failure->failedAt <= $existing->failedAt
                )
            )
        ) {
            return;
        }

        $this->failures[$failure->id] = $failure;
        $this->retryStates[$failure->id] = [
            'status' => 'failed',
            'token' => null,
            'until' => null,
        ];
    }

    /**
     * @throws \InvalidArgumentException When the supplied input violates supported bounds.
     */
    #[\Override]
    public function all(int $limit = 100): array
    {
        if ($limit < 1 || $limit > 1_000) {
            throw new \InvalidArgumentException('Failure list limit must be between 1 and 1000.');
        }

        return array_values(array_slice($this->failures, 0, $limit));
    }

    /**
     * @throws \InvalidArgumentException When the supplied input violates supported bounds.
     * @throws FailureNotFound When the requested failure does not exist.
     * @throws FailureRetryClaimUnavailable When another retry owns the failure.
     * @throws \Exception When generating a claim token fails.
     */
    #[\Override]
    public function claimRetry(string $id, float $leaseSeconds = 30.0): FailureRetryClaim
    {
        self::validateLease($leaseSeconds);
        $failure = $this->failures[$id]
            ?? throw new FailureNotFound(sprintf('Failed message "%s" was not found.', $id));
        $now = Time::fromDate($this->clock->now());
        $state = $this->retryStates[$id];
        if ($state['status'] === 'sent' || ($state['status'] === 'retrying' && $state['until'] > $now)) {
            throw new FailureRetryClaimUnavailable(sprintf(
                'Failed message "%s" is already being retried.',
                $id,
            ));
        }

        $token = ULID::generateMonotonic();
        $expiresAt = Time::add($now, $leaseSeconds);
        $this->retryStates[$id] = [
            'status' => 'retrying',
            'token' => $token,
            'until' => $expiresAt,
        ];

        return new FailureRetryClaim($failure, $token, $expiresAt);
    }

    #[\Override]
    public function clear(): int
    {
        $count = count($this->failures);
        $this->failures = [];
        $this->retryStates = [];

        return $count;
    }

    #[\Override]
    public function find(string $id): ?FailedMessage
    {
        return $this->failures[$id] ?? null;
    }

    #[\Override]
    public function markRetrySent(FailureRetryClaim $claim): bool
    {
        $id = $claim->failure->id;
        if (!$this->matches($id, $claim->token, 'retrying')) {
            return false;
        }
        $this->retryStates[$id] = [
            'status' => 'sent',
            'token' => $claim->token,
            'until' => null,
        ];

        return true;
    }

    #[\Override]
    public function prune(\DateTimeImmutable $before): int
    {
        $removed = 0;
        foreach ($this->failures as $id => $failure) {
            if ($failure->failedAt >= $before || ($this->retryStates[$id]['status'] ?? 'failed') !== 'failed') {
                continue;
            }
            unset($this->failures[$id]);
            unset($this->retryStates[$id]);
            $removed++;
        }

        return $removed;
    }

    #[\Override]
    public function releaseRetry(FailureRetryClaim $claim): bool
    {
        $id = $claim->failure->id;
        if (!$this->matches($id, $claim->token, 'retrying')) {
            return false;
        }
        $this->retryStates[$id] = [
            'status' => 'failed',
            'token' => null,
            'until' => null,
        ];

        return true;
    }

    #[\Override]
    public function remove(string $id): bool
    {
        if (!isset($this->failures[$id])) {
            return false;
        }
        unset($this->failures[$id]);
        unset($this->retryStates[$id]);

        return true;
    }

    #[\Override]
    public function removeRetried(FailureRetryClaim $claim): bool
    {
        $id = $claim->failure->id;
        if (!$this->matches($id, $claim->token, 'sent')) {
            return false;
        }

        return $this->remove($id);
    }

    /**
     * @throws \InvalidArgumentException When the supplied input violates supported bounds.
     */
    private static function validateLease(float $leaseSeconds): void
    {
        if (!is_finite($leaseSeconds) || $leaseSeconds <= 0.0) {
            throw new \InvalidArgumentException('Failure retry claim lease must be positive and finite.');
        }
    }

    private function matches(string $id, string $token, string $status): bool
    {
        $state = $this->retryStates[$id] ?? null;

        return $state !== null && $state['status'] === $status && $state['token'] === $token;
    }
}
