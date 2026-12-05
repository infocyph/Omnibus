<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Integration\CacheLayer;

use Infocyph\CacheLayer\Cache\Lock\LockHandle;
use Infocyph\CacheLayer\Cache\Lock\MemcachedLockProvider;
use Infocyph\CacheLayer\Cache\Lock\RedisLockProvider;

final readonly class DetachedLeaseAdapter implements DetachedLeaseProvider
{
    public function __construct(private RedisLockProvider|MemcachedLockProvider $inner) {}

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function acquire(string $key, float $waitSeconds, float $leaseSeconds = 30.0): ?LockHandle
    {
        return $this->inner->acquire($key, $waitSeconds, $leaseSeconds);
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function refresh(?LockHandle $handle, float $leaseSeconds): bool
    {
        return $this->inner->refresh($handle, $leaseSeconds);
    }

    #[\Override]
    public function release(?LockHandle $handle): void
    {
        $this->inner->release($handle);
    }
}
