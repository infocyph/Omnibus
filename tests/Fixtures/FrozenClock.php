<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Fixtures;

use Psr\Clock\ClockInterface;

final class FrozenClock implements ClockInterface
{
    public function __construct(private \DateTimeImmutable $time)
    {
    }

    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return $this->time;
    }

    public function advance(string $interval): void
    {
        $this->time = $this->time->modify($interval);
    }
}
