<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Node\Adapter;

use Infocyph\CacheLayer\Cache\Adapter\AbstractCacheAdapter;
use Infocyph\CacheLayer\Cache\Adapter\AtomicCachePoolInterface;
use Infocyph\CacheLayer\Cache\Adapter\ConditionalAtomicCachePoolInterface;
use Infocyph\CacheLayer\Cache\Adapter\DelegatesAtomicOperations;
use Infocyph\CacheLayer\Cache\Adapter\InternalCachePoolInterface;
use Infocyph\CacheLayer\Cache\Adapter\TagGenerationCacheInterface;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Cache\Metrics\CacheMetricsCollectorInterface;
use Infocyph\CacheLayer\Cache\Metrics\InMemoryCacheMetricsCollector;
use Psr\Cache\CacheItemInterface;
use Throwable;

final class NodeCacheAdapter extends AbstractCacheAdapter implements ConditionalAtomicCachePoolInterface, TagGenerationCacheInterface
{
    use DelegatesAtomicOperations;

    private bool $l1Readable = true;

    private int $l1Version = 0;

    public function __construct(
        private readonly ?InternalCachePoolInterface $l1,
        private readonly NodeSqliteCacheAdapter $l2,
        private readonly bool $failOpen = true,
        private readonly CacheMetricsCollectorInterface $metrics = new InMemoryCacheMetricsCollector(),
    ) {}

    #[\Override]
    public function assertOptionsCompatible(CacheOptions $options): void
    {
        parent::assertOptionsCompatible($options);
        $this->l2->assertOptionsCompatible($options);
        if ($this->l1 instanceof AbstractCacheAdapter) {
            $this->l1->assertOptionsCompatible($options);
        }
    }

    #[\Override]
    public function assertStorageIdentityCompatible(string $storageIdentity): void
    {
        parent::assertStorageIdentityCompatible($storageIdentity);
        $this->l2->assertStorageIdentityCompatible($storageIdentity);
        if ($this->l1 instanceof AbstractCacheAdapter) {
            $this->l1->assertStorageIdentityCompatible($storageIdentity);
        }
    }

    /** @internal */
    public function atomicAuthority(): ?AtomicCachePoolInterface
    {
        return $this->l1 === null ? $this->l2 : null;
    }

    /**
     * @throws Throwable
     */
    #[\Override]
    public function clear(): bool
    {
        $l2 = $this->attempt(fn(): bool => $this->l2->clear(), false, 'l2_failure');
        $version = ++$this->l1Version;
        $l1 = $this->l1 === null || !$this->l1Readable
            || $this->attempt(fn(): bool => $this->l1->clear(), false, 'l1_failure');
        $this->checkL1Update($l1, $version);
        $this->clearDeferred();

        return $l2 && $l1;
    }

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function configureOptions(CacheOptions $options): void
    {
        $this->assertOptionsCompatible($options);
        parent::configureOptions($options);
        $this->l2->configureOptions($options);
        if ($this->l1 instanceof AbstractCacheAdapter) {
            $this->l1->configureOptions($options);
        }
    }

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function configureStorageIdentity(string $storageIdentity): void
    {
        $this->assertStorageIdentityCompatible($storageIdentity);
        parent::configureStorageIdentity($storageIdentity);
        $this->l2->configureStorageIdentity($storageIdentity);
        if ($this->l1 instanceof AbstractCacheAdapter) {
            $this->l1->configureStorageIdentity($storageIdentity);
        }
    }

    /**
     * @throws Throwable
     */
    #[\Override]
    public function deleteItem(string $key): bool
    {
        $this->discardDeferredKey($key);
        $l2 = $this->attempt(fn(): bool => $this->l2->deleteItem($key), false, 'l2_failure');
        $version = ++$this->l1Version;
        $l1 = $this->l1 === null || !$this->l1Readable
            || $this->attempt(fn(): bool => $this->l1->deleteItem($key), false, 'l1_failure');
        $this->checkL1Update($l1, $version);

        return $l2 && $l1;
    }

    /**
     * @param array<array-key, string> $keys
     * @throws Throwable
     */
    #[\Override]
    public function deleteItems(array $keys): bool
    {
        $this->discardDeferredKeys($keys);
        $l2 = $this->attempt(fn(): bool => $this->l2->deleteItems($keys), false, 'l2_failure');
        $version = ++$this->l1Version;
        $l1 = $this->l1 === null || !$this->l1Readable
            || $this->attempt(fn(): bool => $this->l1->deleteItems($keys), false, 'l1_failure');
        $this->checkL1Update($l1, $version);

        return $l2 && $l1;
    }

    /** @internal */
    public function fencedAuthority(): ?NodeSqliteCacheAdapter
    {
        return $this->supportsAtomicCache() ? $this->l2 : null;
    }

    /**
     * @throws Throwable
     */
    #[\Override]
    public function getItem(string $key): CacheItem
    {
        $pending = $this->deferredRead($key);
        if ($pending !== null) {
            return $pending;
        }

        if ($this->l1 !== null && $this->l1Readable) {
            $l1 = $this->attempt(
                fn(): CacheItemInterface => $this->l1->getItem($key),
                $this->genericMiss($key),
                'l1_failure',
            );
            if ($l1->isHit()) {
                return $this->copyAtomicItem($l1);
            }
        }

        $version = $this->l1Version;
        $l2 = $this->attempt(
            fn(): CacheItemInterface => $this->l2->getItem($key),
            $this->genericMiss($key),
            'l2_failure',
        );
        if (!$l2->isHit()) {
            return $this->genericMiss($key);
        }

        $item = $this->copyAtomicItem($l2);
        if ($this->l1 !== null && $this->l1Readable && $this->l1Version === $version) {
            $this->checkL1Update($this->saveOneInto($this->l1, $item, 'l1_failure'), $version);
        }

        return $item;
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     * @throws Throwable
     */
    #[\Override]
    public function getTagGenerations(array $tags): array
    {
        $cached = !$this->l1Readable || !($this->l1 instanceof TagGenerationCacheInterface)
            ? []
            : $this->attempt(fn(): array => $this->l1->readTagGenerations($tags), [], 'l1_failure');
        $missing = array_values(array_diff($tags, array_keys($cached)));
        if ($missing === []) {
            return $cached;
        }

        $version = $this->l1Version;
        $loaded = $this->attempt(
            fn(): array => $this->l2->getTagGenerations($missing),
            $this->freshGenerations($missing),
            'l2_failure',
        );
        if ($this->l1Readable && $this->l1 instanceof TagGenerationCacheInterface && $this->l1Version === $version) {
            $stored = $this->attempt(fn(): bool => $this->l1->storeTagGenerations($loaded), false, 'l1_failure');
            $this->checkL1Update($stored, $version);
        }

        return $cached + $loaded;
    }

    /**
     * @throws Throwable
     */
    #[\Override]
    public function hasItem(string $key): bool
    {
        return $this->getItem($key)->isHit();
    }

    public function isAuthoritative(): bool
    {
        return $this->l1 === null || !$this->l1Readable;
    }

    /**
     * @param list<string> $keys
     * @return array<string, CacheItem>
     * @throws Throwable
     */
    #[\Override]
    public function multiFetch(array $keys): array
    {
        [$results, $misses] = $this->readL1($keys);
        $version = $this->l1Version;
        $promote = $this->readL2($misses, $results);

        if ($promote !== [] && $this->l1 !== null && $this->l1Readable && $this->l1Version === $version) {
            $stored = $this->saveInto($this->l1, $promote, 'l1_failure');
            $this->checkL1Update($stored, $version);
            if ($stored && $this->l1Readable) {
                $this->metric('l2_batch_promote', count($promote));
            }
        }

        $ordered = [];
        foreach ($keys as $key) {
            $ordered[$key] = $results[$key] ?? $this->genericMiss($key);
        }

        return $ordered;
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     * @throws Throwable
     */
    #[\Override]
    public function readTagGenerations(array $tags): array
    {
        return $this->getTagGenerations($tags);
    }

    /**
     * @param list<string> $tags
     * @throws Throwable
     */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        $l2 = $this->attempt(fn(): bool => $this->l2->rotateTagGenerations($tags), false, 'l2_failure');
        $version = ++$this->l1Version;
        if (!$l2 || !$this->l1Readable || !($this->l1 instanceof TagGenerationCacheInterface)) {
            return $l2;
        }

        $fenced = $this->attempt(fn(): bool => $this->l1->rotateTagGenerations($tags), false, 'l1_failure');
        $generations = $this->attempt(fn(): array => $this->l2->getTagGenerations($tags), [], 'l2_failure');
        $stored = $generations !== []
            && $this->attempt(fn(): bool => $this->l1->storeTagGenerations($generations), false, 'l1_failure');
        $this->checkL1Update($fenced && $stored, $version);

        return $fenced && $stored;
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws Throwable
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        if (!$this->supportsItem($item)) {
            return false;
        }

        $stored = $this->saveOneInto($this->l2, $item, 'l2_failure');
        if (!$stored) {
            return false;
        }
        if ($this->l1 === null || !$this->l1Readable) {
            return true;
        }

        $version = ++$this->l1Version;
        $l1Stored = $this->saveOneInto($this->l1, $item, 'l1_failure');
        $this->checkL1Update($l1Stored, $version);

        return $l1Stored;
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws Throwable
     */
    #[\Override]
    public function saveItems(array $items): bool
    {
        foreach ($items as $item) {
            if (!$this->supportsItem($item)) {
                return false;
            }
        }

        $stored = $this->saveInto($this->l2, $items, 'l2_failure');
        if (!$stored) {
            return false;
        }
        if ($this->l1 === null || !$this->l1Readable) {
            return true;
        }

        $version = ++$this->l1Version;
        $l1Stored = $this->saveInto($this->l1, $items, 'l1_failure');
        $this->checkL1Update($l1Stored, $version);

        return $l1Stored;
    }

    /**
     * @param array<int|string, string> $generations
     * @throws Throwable
     */
    #[\Override]
    public function storeTagGenerations(array $generations): bool
    {
        if (!$this->attempt(fn(): bool => $this->l2->storeTagGenerations($generations), false, 'l2_failure')) {
            return false;
        }
        if (!$this->l1Readable || !($this->l1 instanceof TagGenerationCacheInterface)) {
            return true;
        }

        $version = ++$this->l1Version;
        $stored = $this->attempt(
            fn(): bool => $this->l1->storeTagGenerations($generations),
            false,
            'l1_failure',
        );
        $this->checkL1Update($stored, $version);

        return $stored;
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @param T $fallback
     * @return T
     * @throws Throwable
     */
    private function attempt(callable $operation, mixed $fallback, string $failureMetric): mixed
    {
        try {
            return $operation();
        } catch (Throwable $failure) {
            $this->disableL1();
            $this->metric($failureMetric);
            if (!$this->failOpen) {
                throw $failure;
            }

            return $fallback;
        }
    }

    private function checkL1Update(bool $successful, int $version): void
    {
        if ($this->l1Version !== $version) {
            $this->disableL1(flushAgain: true);
        } elseif (!$successful) {
            $this->disableL1();
        }
    }

    private function disableL1(bool $flushAgain = false): void
    {
        if (!$this->l1Readable && !$flushAgain) {
            return;
        }

        $this->l1Readable = false;

        try {
            $this->l1?->clear();
        } catch (Throwable) {
            $this->metric('l1_clear_failure');
        }
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     */
    private function freshGenerations(array $tags): array
    {
        $generations = [];
        foreach ($tags as $tag) {
            $generations[$tag] = self::newGeneration();
        }

        return $generations;
    }

    private function metric(string $name, int $amount = 1): void
    {
        if ($amount > 0) {
            $this->metrics->increment(self::class, $name, $amount);
        }
    }

    /**
     * @param list<string> $keys
     * @return array{array<string, CacheItem>, list<string>}
     * @throws Throwable
     */
    private function readL1(array $keys): array
    {
        if ($this->l1 === null || !$this->l1Readable || $keys === []) {
            return [[], $keys];
        }

        $l1Items = $this->attempt(fn(): array => $this->readPool($this->l1, $keys), [], 'l1_failure');
        $results = [];
        $misses = [];
        foreach ($keys as $key) {
            $item = $l1Items[$key] ?? null;
            if ($item instanceof CacheItemInterface && $item->isHit()) {
                $results[$key] = $this->copyAtomicItem($item);

                continue;
            }
            $misses[] = $key;
        }
        $this->metric('l1_batch_hit', count($keys) - count($misses));
        $this->metric('l1_batch_miss', count($misses));

        return [$results, $misses];
    }

    /**
     * @param list<string> $keys
     * @param array<string, CacheItem> $results
     * @return array<string, CacheItem>
     * @throws Throwable
     */
    private function readL2(array $keys, array &$results): array
    {
        if ($keys === []) {
            return [];
        }

        $items = $this->attempt(fn(): array => $this->l2->multiFetch($keys), [], 'l2_failure');
        $hits = [];
        foreach ($keys as $key) {
            $item = $items[$key] ?? null;
            if ($item instanceof CacheItemInterface && $item->isHit()) {
                $hits[$key] = $this->copyAtomicItem($item);
                $results[$key] = $hits[$key];
            }
        }
        $this->metric('l2_batch_hit', count($hits));
        $this->metric('l2_batch_miss', count($keys) - count($hits));

        return $hits;
    }

    /**
     * @param list<string> $keys
     * @return array<string, CacheItemInterface>
     */
    private function readPool(InternalCachePoolInterface $pool, array $keys): array
    {
        return $pool->multiFetch($keys);
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws Throwable
     */
    private function saveInto(
        InternalCachePoolInterface $pool,
        array $items,
        string $failureMetric,
    ): bool {
        return $this->attempt(function () use ($pool, $items): bool {
            $targets = [];
            foreach ($items as $item) {
                $targets[$item->getKey()] = $this->atomicTarget($pool, $item);
            }

            return $pool->saveItems($targets);
        }, false, $failureMetric);
    }

    /**
     * @throws Throwable
     */
    private function saveOneInto(
        InternalCachePoolInterface $pool,
        CacheItemInterface $item,
        string $failureMetric,
    ): bool {
        return $this->attempt(fn(): bool => $pool->save($this->atomicTarget($pool, $item)), false, $failureMetric);
    }
}
