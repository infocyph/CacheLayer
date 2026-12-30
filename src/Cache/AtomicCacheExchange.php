<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache;

use DateInterval;
use DateTimeInterface;
use Infocyph\CacheLayer\Cache\Adapter\RedisCacheAdapter;
use Infocyph\CacheLayer\Cache\Metrics\CacheMetricsCollectorInterface;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Psr\Cache\CacheItemInterface;

/** Native compare-and-delete and replacement for live, untagged records. */
final readonly class AtomicCacheExchange
{
    use CacheBackendOperations;

    /** @internal Obtain this capability through Cache::atomicExchange(). */
    public function __construct(
        private RedisCacheAdapter $adapter,
        private CacheOptions $options,
        private ?CacheMetricsCollectorInterface $metrics,
    ) {}

    /**
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    public function compareAndDelete(string $key, mixed $expected): bool
    {
        CacheInput::key($key);

        return $this->backend(
            fn(): bool => $this->adapter->atomicCompareAndDelete($key, $expected),
            false,
            'atomic_compare_and_delete',
        );
    }

    /**
     * Replace the record and return its previous live value, or the supplied default.
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    public function getAndSet(
        string $key,
        mixed $value,
        DateInterval|DateTimeInterface|int|null $ttl = null,
        mixed $default = null,
    ): mixed {
        CacheInput::key($key);
        $ttlSeconds = CacheInput::ttl($ttl);
        if ($ttlSeconds !== null && $ttlSeconds <= 0) {
            return $default;
        }
        $item = $this->adapter->createItem($key)->set($value)->expiresAfter($ttlSeconds);
        $previous = $this->backend(
            fn(): CacheItemInterface => $this->adapter->atomicGetAndSet($item),
            null,
            'atomic_get_and_set',
        );

        return $previous?->isHit() === true ? $previous->get() : $default;
    }
}
