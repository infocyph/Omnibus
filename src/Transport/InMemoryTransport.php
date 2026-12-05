<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Transport;

use Infocyph\Omnibus\Envelope\AttemptStamp;
use Infocyph\Omnibus\Envelope\DelayStamp;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\UID\ULID;
use Psr\Clock\ClockInterface;

final class InMemoryTransport implements Transport
{
    /**
     * @var array<string, array<int, array{
     *     envelope: Envelope,
     *     available_at: float,
     *     attempt: int
     * }>>
     */
    private array $queues = [];

    /**
     * @var array<string, array{
     *     envelope: Envelope,
     *     queue: string,
     *     expires_at: float,
     *     attempt: int
     * }>
     */
    private array $reserved = [];

    public function __construct(private readonly ClockInterface $clock) {}

    /**
     * @throws InvalidReservation When the receipt no longer owns the reservation.
     */
    #[\Override]
    public function acknowledge(Reservation $reservation): void
    {
        $this->forget($reservation);
    }

    /**
     * @throws \InvalidArgumentException When input, configuration or timestamps violate supported bounds.
     * @throws \Exception When identifier generation fails.
     * @throws \LogicException When recorded state or claim ownership is inconsistent.
     */
    #[\Override]
    public function receive(string $queue, int $limit = 1, float $visibilitySeconds = 60.0): iterable
    {
        self::validateReceive($queue, $limit, $visibilitySeconds);

        $now = $this->timestamp();
        $this->restoreExpired($now);
        if (!isset($this->queues[$queue])) {
            return [];
        }

        $deliveries = [];
        $selected = [];
        $reservations = [];
        foreach ($this->queues[$queue] as $index => $item) {
            if ($item['available_at'] > $now) {
                continue;
            }

            $attempt = $item['attempt'] + 1;
            $receipt = ULID::generateMonotonic();
            $envelope = $item['envelope']->with(new AttemptStamp($attempt));
            $messageId = $envelope->last(MessageIdStamp::class);
            if (!$messageId instanceof MessageIdStamp) {
                throw new \LogicException('Queued envelopes must have a message ID.');
            }
            $reservations[$receipt] = [
                'envelope' => $item['envelope'],
                'queue' => $queue,
                'expires_at' => $now + $visibilitySeconds,
                'attempt' => $attempt,
            ];
            $deliveries[] = Reservation::decoded($receipt, $queue, $envelope, $attempt, $messageId->id);
            $selected[] = $index;
            if (count($deliveries) === $limit) {
                break;
            }
        }

        foreach ($selected as $index) {
            unset($this->queues[$queue][$index]);
        }
        if ($this->queues[$queue] === []) {
            unset($this->queues[$queue]);
        }
        foreach ($reservations as $receipt => $reservation) {
            $this->reserved[$receipt] = $reservation;
        }

        return $deliveries;
    }

    /**
     * @throws InvalidReservation When the receipt no longer owns the reservation.
     */
    #[\Override]
    public function reject(Reservation $reservation): void
    {
        $this->forget($reservation);
    }

    /**
     * @throws \InvalidArgumentException When input, configuration or timestamps violate supported bounds.
     * @throws InvalidReservation When the receipt no longer owns the reservation.
     */
    #[\Override]
    public function release(Reservation $reservation, float $delaySeconds = 0.0): void
    {
        if (!is_finite($delaySeconds) || $delaySeconds < 0.0) {
            throw new \InvalidArgumentException('Release delay must be a finite non-negative number.');
        }

        $availableAt = $this->timestamp() + $delaySeconds;
        $item = $this->forget($reservation);
        $this->queues[$reservation->queue][] = [
            'envelope' => $item['envelope'],
            'available_at' => $availableAt,
            'attempt' => $item['attempt'],
        ];
    }

    /**
     * @throws \InvalidArgumentException When input, configuration or timestamps violate supported bounds.
     * @throws \Exception When identifier generation fails.
     */
    #[\Override]
    public function send(Envelope $envelope, string $queue): Envelope
    {
        QueueName::assert($queue);
        if (!$envelope->last(MessageIdStamp::class) instanceof MessageIdStamp) {
            $envelope = $envelope->with(new MessageIdStamp(ULID::generateMonotonic()));
        }
        $delayStamp = $envelope->last(DelayStamp::class);
        $delay = $delayStamp instanceof DelayStamp ? $delayStamp->seconds : 0.0;
        $this->queues[$queue][] = [
            'envelope' => $envelope,
            'available_at' => $this->timestamp() + $delay,
            'attempt' => 0,
        ];

        return $envelope;
    }

    /**
     * @throws \InvalidArgumentException When input, configuration or timestamps violate supported bounds.
     */
    #[\Override]
    public function size(string $queue): int
    {
        QueueName::assert($queue);
        $now = $this->timestamp();
        $this->restoreExpired($now);
        $ready = 0;
        foreach ($this->queues[$queue] ?? [] as $item) {
            $ready += $item['available_at'] <= $now ? 1 : 0;
        }

        return $ready;
    }

    /** @throws \InvalidArgumentException */
    private static function validateReceive(string $queue, int $limit, float $visibilitySeconds): void
    {
        QueueName::assert($queue);
        if (
            $limit < 1
            || $limit > 1_000
            || !is_finite($visibilitySeconds)
            || $visibilitySeconds <= 0.0
        ) {
            throw new \InvalidArgumentException(
                'Receive limit must be between 1 and 1000 and visibility timeout must be positive.',
            );
        }
    }

    /**
     * @return array{
     *     envelope: Envelope,
     *     queue: string,
     *     expires_at: float,
     *     attempt: int
     * }
     * @throws InvalidReservation When the receipt no longer owns the reservation.
     */
    private function forget(Reservation $reservation): array
    {
        $item = $this->reserved[$reservation->receipt] ?? null;
        if ($item === null || $item['queue'] !== $reservation->queue) {
            throw new InvalidReservation(sprintf('Reservation "%s" is no longer active.', $reservation->receipt));
        }

        unset($this->reserved[$reservation->receipt]);

        return $item;
    }

    private function restoreExpired(float $now): void
    {
        foreach ($this->reserved as $receipt => $item) {
            if ($item['expires_at'] > $now) {
                continue;
            }
            $this->queues[$item['queue']][] = [
                'envelope' => $item['envelope'],
                'available_at' => $now,
                'attempt' => $item['attempt'],
            ];
            unset($this->reserved[$receipt]);
        }
    }

    private function timestamp(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
