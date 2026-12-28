<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache;

use DateInterval;
use DateTimeInterface;
use Infocyph\CacheLayer\Cache\Adapter\AtomicCachePoolInterface;
use Infocyph\CacheLayer\Cache\Adapter\ConditionalAtomicCachePoolInterface;
use Infocyph\CacheLayer\Cache\Adapter\InternalCachePoolInterface;
use Infocyph\CacheLayer\Cache\Metrics\CacheMetricsCollectorInterface;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Node\Adapter\NodeCacheAdapter;
use Infocyph\CacheLayer\Node\Adapter\NodeSqliteCacheAdapter;
use Psr\Cache\CacheItemInterface;
use Throwable;

/** @internal Exposed through AtomicCacheProviderInterface::atomic(). */
final class AtomicCache implements AtomicCacheInterface
{
    public function __construct(
        private readonly AtomicCachePoolInterface $adapter,
        private readonly CacheOptions $options,
        private ?CacheMetricsCollectorInterface $metrics,
    ) {}

    public static function fromAdapter(
        InternalCachePoolInterface $adapter,
        CacheOptions $options,
        ?CacheMetricsCollectorInterface $metrics,
    ): ?self {
        if (!$adapter instanceof AtomicCachePoolInterface) {
            return null;
        }
        if ($adapter instanceof ConditionalAtomicCachePoolInterface && !$adapter->supportsAtomicCache()) {
            return null;
        }

        return new self($adapter, $options, $metrics);
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function compareAndSet(
        string $key,
        mixed $expected,
        mixed $replacement,
        DateInterval|DateTimeInterface|int|null $ttl = null,
    ): bool {
        CacheInput::key($key);
        $ttlSeconds = CacheInput::ttl($ttl);
        $this->metric('atomic_compare_and_set');
        if ($ttlSeconds !== null && $ttlSeconds <= 0) {
            $this->metric('atomic_compare_and_set_miss');

            return false;
        }

        $item = $this->adapter->createItem($key)->set($replacement)->expiresAfter($ttlSeconds);
        $stored = $this->backend(
            fn(): bool => $this->adapter->atomicCompareAndSet($key, $expected, $item),
            false,
        );
        $this->metric($stored ? 'atomic_compare_and_set_success' : 'atomic_compare_and_set_miss');

        return $stored;
    }

    /** @return array{adapter: class-string, scope: string} */
    public function describeAuthority(): array
    {
        $adapter = $this->adapter;
        while ($adapter instanceof NodeCacheAdapter || $adapter instanceof Adapter\TieredCacheAdapter) {
            $authority = $adapter->atomicAuthority();
            if ($authority === null) {
                break;
            }
            $adapter = $authority;
        }

        return [
            'adapter' => $adapter::class,
            'scope' => match ($adapter::class) {
                Adapter\ArrayCacheAdapter::class, Adapter\WeakMapCacheAdapter::class => 'instance',
                Adapter\ApcuCacheAdapter::class => 'apcu-segment',
                Adapter\SharedMemoryCacheAdapter::class => 'system-v-segment',
                Adapter\FileCacheAdapter::class, Adapter\PhpFilesCacheAdapter::class => 'filesystem',
                Adapter\MemcachedCacheAdapter::class => 'memcached-key',
                Adapter\RedisCacheAdapter::class, Adapter\ValkeyCacheAdapter::class => 'redis-primary-key',
                Adapter\RedisClusterCacheAdapter::class => 'redis-cluster-slot',
                Adapter\MongoDbCacheAdapter::class => 'mongodb-document',
                Adapter\ScyllaDbCacheAdapter::class => 'scylla-partition',
                Adapter\PdoCacheAdapter::class => 'pdo-table',
                NodeSqliteCacheAdapter::class => 'node-sqlite-database',
                default => 'adapter-defined',
            },
        ];
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function getAndDelete(string $key, mixed $default = null): mixed
    {
        CacheInput::key($key);
        $item = $this->backend(
            fn(): CacheItemInterface => $this->adapter->atomicGetAndDelete($key),
            $this->adapter->createItem($key),
        );
        $this->metric('atomic_get_and_delete');
        if (!$item->isHit()) {
            $this->metric('atomic_get_and_delete_miss');

            return $default;
        }
        $this->metric('atomic_get_and_delete_hit');

        return $item->get();
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function setIfAbsent(
        string $key,
        mixed $value,
        DateInterval|DateTimeInterface|int|null $ttl = null,
    ): bool {
        CacheInput::key($key);
        $ttlSeconds = CacheInput::ttl($ttl);
        $this->metric('atomic_set_if_absent');
        if ($ttlSeconds !== null && $ttlSeconds <= 0) {
            $this->metric('atomic_set_if_absent_miss');

            return false;
        }

        $item = $this->adapter->createItem($key)->set($value)->expiresAfter($ttlSeconds);
        $stored = $this->backend(
            fn(): bool => $this->adapter->atomicSetIfAbsent($item),
            false,
        );
        $this->metric($stored ? 'atomic_set_if_absent_success' : 'atomic_set_if_absent_miss');

        return $stored;
    }

    /** @internal */
    public function setMetricsCollector(?CacheMetricsCollectorInterface $metrics): void
    {
        $this->metrics = $metrics;
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @param T $fallback
     * @return T
     * @throws CacheBackendException
     */
    private function backend(callable $operation, mixed $fallback): mixed
    {
        try {
            return $operation();
        } catch (Throwable $failure) {
            $this->metric('backend_failure');
            if (!$this->options->failOpen) {
                throw $failure instanceof CacheBackendException
                    ? $failure
                    : new CacheBackendException('Cache backend operation failed.', 0, $failure);
            }

            return $fallback;
        }
    }

    private function metric(string $name): void
    {
        $this->metrics?->increment($this->adapter::class, $name);
    }
}
