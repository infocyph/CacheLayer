<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Support\RedisValueGuard;
use Psr\Cache\CacheItemInterface;
use RuntimeException;

final class RedisClusterCacheAdapter extends AbstractCacheAdapter implements AtomicCachePoolInterface
{
    use RedisClusterAtomicOperations;

    private const int BUCKET_COUNT = 128;

    private const int TRANSACTION_MODE = 1;

    private readonly object $cluster;

    private readonly string $namespace;

    /**
     * @param list<string> $seeds
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    public function __construct(
        string $namespace = 'default',
        array $seeds = ['127.0.0.1:6379'],
        float $timeout = 1.0,
        float $readTimeout = 1.0,
        bool $persistent = false,
        ?object $client = null,
    ) {
        if ($client === null) {
            if (!class_exists(\RedisCluster::class)) {
                throw new RuntimeException('phpredis RedisCluster support is not loaded');
            }
            $client = new \RedisCluster(null, $seeds, $timeout, $readTimeout, $persistent);
        }
        foreach (['del', 'eval', 'exists', 'get', 'mget', 'mset', 'multi', 'set', 'setex'] as $method) {
            if (!method_exists($client, $method)) {
                throw new RuntimeException("Redis Cluster client must expose {$method}().");
            }
        }
        $this->namespace = CacheInput::namespace($namespace);
        $this->cluster = $client;
    }

    #[\Override]
    public function clear(): bool
    {
        for ($bucket = 0; $bucket < self::BUCKET_COUNT; ++$bucket) {
            if (!$this->call('set', $this->generationKey($bucket), self::newGeneration())) {
                return false;
            }
        }
        $this->clearDeferred();

        return true;
    }

    #[\Override]
    public function deleteItem(string $key): bool
    {
        $this->discardDeferredKey($key);

        return $this->call('del', $this->mapData($key)) !== false;
    }

    /** @param array<array-key, string> $keys */
    #[\Override]
    public function deleteItems(array $keys): bool
    {
        $this->discardDeferredKeys($keys);

        return array_all(
            CacheInput::groupByBucket(array_values($keys), self::BUCKET_COUNT),
            fn(array $group, int $bucket): bool => $this->call('del', $this->bucketKeys($bucket, ':d:', $group)) !== false,
        );
    }

    public function getClient(): object
    {
        return $this->cluster;
    }

    /**
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function getItem(string $key): CacheItem
    {
        $bucket = CacheInput::bucket($key, self::BUCKET_COUNT);
        $values = $this->readBatch([$this->generationKey($bucket), $this->prefix($bucket) . ':d:' . $key]);
        $generation = $this->namespaceGeneration($bucket, $values[0] ?? null);
        $blob = $values[1] ?? null;
        $record = is_string($blob) ? $this->decodeStateRecord($blob, $key) : null;
        if ($record !== null && $record->namespaceGeneration === $generation) {
            return $this->genericItemFromRecord($key, $record);
        }

        return $this->genericMiss($key);
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     * @throws RuntimeException
     */
    #[\Override]
    public function getTagGenerations(array $tags): array
    {
        $generations = [];
        foreach (CacheInput::groupByBucket($tags, self::BUCKET_COUNT) as $bucket => $group) {
            $physical = $this->bucketKeys($bucket, ':m:tag:', $group);
            $values = $this->readBatch($physical);
            foreach ($group as $index => $tag) {
                $generations[$tag] = $this->initializeGeneration(
                    $physical[$index],
                    $values[$index] ?? null,
                    'Unable to initialize Redis Cluster tag generation.',
                );
            }
        }

        return $generations;
    }

    /**
     * @param list<string> $keys
     * @return array<string, CacheItem>
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function multiFetch(array $keys): array
    {
        $items = [];
        foreach (CacheInput::groupByBucket($keys, self::BUCKET_COUNT) as $bucket => $group) {
            $items += $this->fetchBucket($bucket, $group);
        }

        $ordered = [];
        foreach ($keys as $key) {
            $ordered[$key] = $items[$key] ?? $this->genericMiss($key);
        }

        return $ordered;
    }

    /** @param list<string> $tags */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        foreach (CacheInput::groupByBucket($tags, self::BUCKET_COUNT) as $bucket => $group) {
            $prefix = $this->prefix($bucket) . ':m:tag:';
            $generations = [];
            foreach ($group as $tag) {
                $generations[$prefix . $tag] = self::newGeneration();
            }
            if (!$this->call('mset', $generations)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws RuntimeException
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        if (!$this->supportsItem($item)) {
            return false;
        }
        $expiration = CachePayloadCodec::expirationFromItem($item);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return $this->deleteItem($item->getKey());
        }
        $key = $item->getKey();
        $bucket = CacheInput::bucket($key, self::BUCKET_COUNT);
        $physical = $this->prefix($bucket) . ':d:' . $key;
        $generation = $this->namespaceGeneration($bucket);
        $blob = $this->encodeItem($item, $expiration['expiresAt'], $generation);

        return (bool) ($expiration['ttl'] === null
            ? $this->call('set', $physical, $blob)
            : $this->call('setex', $physical, max(1, $expiration['ttl']), $blob));
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function saveItems(array $items): bool
    {
        foreach ($items as $item) {
            if (!$this->supportsItem($item)) {
                return false;
            }
        }

        return array_all(
            $this->groupItemsByBucket($items),
            fn(array $group, int $bucket): bool => $this->saveBucket($bucket, $group),
        );
    }

    /**
     * @param list<string> $keys
     * @return list<string>
     */
    private function bucketKeys(int $bucket, string $type, array $keys): array
    {
        $prefix = $this->prefix($bucket) . $type;
        $physical = [];
        foreach ($keys as $key) {
            $physical[] = $prefix . $key;
        }

        return $physical;
    }

    private function call(string $method, mixed ...$arguments): mixed
    {
        return $this->cluster->{$method}(...$arguments);
    }

    private function callObject(object $target, string $method, mixed ...$arguments): mixed
    {
        $callable = [$target, $method];
        if (!is_callable($callable)) {
            return false;
        }

        return $callable(...$arguments);
    }

    /**
     * @param list<string> $arguments
     * @throws RuntimeException
     */
    private function evaluateScript(string $script, array $arguments, int $numKeys): mixed
    {
        return $this->cluster instanceof \RedisCluster
            ? RedisValueGuard::evaluateScript($this->cluster, $script, $arguments, $numKeys, $this->options()->redisScriptCache)
            : $this->call('eval', $script, $arguments, $numKeys);
    }

    /**
     * @param list<string> $keys
     * @return array<string, CacheItem>
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws RuntimeException
     */
    private function fetchBucket(int $bucket, array $keys): array
    {
        $prefix = $this->prefix($bucket);
        $physical = [$prefix . ':m:generation'];
        foreach ($keys as $key) {
            $physical[] = $prefix . ':d:' . $key;
        }
        $values = $this->readBatch($physical);
        $generation = $this->namespaceGeneration($bucket, $values[0] ?? null);
        $items = [];
        foreach ($keys as $index => $key) {
            $blob = $values[$index + 1] ?? null;
            $record = is_string($blob) ? $this->decodeStateRecord($blob, $key) : null;
            if ($record !== null && $record->namespaceGeneration === $generation) {
                $items[$key] = $this->genericItemFromRecord($key, $record);

                continue;
            }
            $items[$key] = $this->genericMiss($key);
        }

        return $items;
    }

    private function generationKey(int $bucket): string
    {
        return $this->prefix($bucket) . ':m:generation';
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @return array<int, list<CacheItemInterface>>
     */
    private function groupItemsByBucket(array $items): array
    {
        $groups = [];
        foreach ($items as $item) {
            $groups[CacheInput::bucket($item->getKey(), self::BUCKET_COUNT)][] = $item;
        }

        return $groups;
    }

    /**
     * @throws RuntimeException
     */
    private function initializeGeneration(string $key, mixed $observed, string $failureMessage): string
    {
        $generation = self::normalizeGeneration($observed);
        if ($generation !== null) {
            return $generation;
        }

        $candidate = self::newGeneration();
        $stored = $this->call('set', $key, $candidate, ['nx']);
        $current = $stored ? $candidate : $this->call('get', $key);
        $generation = self::normalizeGeneration($current);
        if ($generation === null) {
            throw new RuntimeException($failureMessage);
        }

        return $generation;
    }

    private function mapData(string $key): string
    {
        return $this->prefix(CacheInput::bucket($key, self::BUCKET_COUNT)) . ':d:' . $key;
    }

    /**
     * @throws RuntimeException
     */
    private function namespaceGeneration(int $bucket, mixed $value = null): string
    {
        $key = $this->generationKey($bucket);
        $value ??= $this->call('get', $key);

        return $this->initializeGeneration(
            $key,
            $value,
            'Unable to initialize Redis Cluster namespace generation.',
        );
    }

    private function prefix(int $bucket): string
    {
        return $this->namespace . ':{' . $this->namespace . '-' . $bucket . '}';
    }

    /**
     * @param list<string> $keys
     * @return list<mixed>
     * @throws RuntimeException
     */
    private function readBatch(array $keys, bool $atomic = false): array
    {
        $count = count($keys);
        $cluster = $this->cluster;
        if ($cluster instanceof \RedisCluster && !$atomic && $this->strictBackendErrors
            && !RedisValueGuard::usesImmediateRawCommands($cluster)) {
            return array_map(static fn(string $key): ?string => RedisValueGuard::read($cluster, $key), $keys);
        }
        if ($this->requiresValidRecords || (($atomic || $this->strictBackendErrors) && $cluster instanceof \RedisCluster)) {
            return AdapterValueNormalizer::requireBatch(
                $this->evaluateScript(RedisValueGuard::READ_STRING_BATCH_SCRIPT, $keys, $count),
                $count,
            );
        }

        return AdapterValueNormalizer::requireBatch($this->call('mget', $keys), $count);
    }

    /**
     * @param list<CacheItemInterface> $items
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     */
    private function saveBucket(int $bucket, array $items): bool
    {
        $prefix = $this->prefix($bucket) . ':d:';
        $generation = $this->namespaceGeneration($bucket);
        $plain = [];
        $expiring = [];
        foreach ($items as $item) {
            $physical = $prefix . $item->getKey();
            $expiration = CachePayloadCodec::expirationFromItem($item);
            if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
                $this->call('del', $physical);

                continue;
            }
            $blob = $this->encodeItem($item, $expiration['expiresAt'], $generation);
            if ($expiration['ttl'] === null) {
                $plain[$physical] = $blob;

                continue;
            }
            $expiring[] = [$physical, $expiration['ttl'], $blob];
        }

        if ($plain !== [] && !$this->call('mset', $plain)) {
            return false;
        }
        if ($expiring === []) {
            return true;
        }

        return $this->saveExpiring($expiring);
    }

    /** @param list<array{0:string, 1:int, 2:string}> $records */
    private function saveExpiring(array $records): bool
    {
        $transaction = $this->call('multi', self::TRANSACTION_MODE);
        if (!is_object($transaction)) {
            return false;
        }
        foreach ($records as [$key, $ttl, $blob]) {
            $this->callObject($transaction, 'setex', $key, $ttl, $blob);
        }
        $results = $this->callObject($transaction, 'exec');

        return is_array($results)
            && count($results) === count($records)
            && AdapterValueNormalizer::allTrue($results);
    }
}
