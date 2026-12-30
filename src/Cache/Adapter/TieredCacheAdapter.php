<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Closure;
use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Cache\Metrics\CacheMetricsCollectorInterface;
use Infocyph\CacheLayer\Cache\Metrics\InMemoryCacheMetricsCollector;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use InvalidArgumentException;
use LogicException;
use Psr\Cache\CacheItemInterface;

final class TieredCacheAdapter extends AbstractCacheAdapter implements ConditionalAtomicCachePoolInterface
{
    use DelegatesAtomicOperations;

    private readonly ?SharedTierRecovery $sharedRecovery;

    /** @var array<int, int> */
    private readonly array $upperTierTtlSeconds;

    private int $activeMutations = 0;

    private bool $l1Readable = true;

    private int $mutationVersion = 0;

    /** @var non-empty-list<InternalCachePoolInterface> */
    private array $pools;

    private bool $requestMemoReleased = false;

    private bool $selectingPromotions = false;

    private ?CacheMetricsCollectorInterface $tierMetrics = null;

    /**
     * @param list<InternalCachePoolInterface> $pools
     * @param array<array-key, mixed> $upperTierTtlSeconds
     * @param (Closure(string): bool)|null $promoteKey
     * @throws InvalidArgumentException
     * @throws CacheInvalidArgumentException
     */
    public function __construct(
        array $pools,
        private readonly bool $writeToL1 = true,
        private readonly CacheMetricsCollectorInterface $metrics = new InMemoryCacheMetricsCollector(),
        bool $authoritativeOnly = false,
        array $upperTierTtlSeconds = [],
        private readonly bool $promoteOnRead = true,
        private readonly ?Closure $promoteKey = null,
        bool $sharedRecovery = false,
    ) {
        if ($pools === []) {
            throw new InvalidArgumentException('A tiered cache requires at least one pool.');
        }
        $last = count($pools) - 1;
        $this->upperTierTtlSeconds = CacheInput::upperTierTtlCaps($upperTierTtlSeconds, $authoritativeOnly ? 0 : $last);
        $this->pools = $authoritativeOnly ? [$pools[$last]] : $pools;
        $this->sharedRecovery = $sharedRecovery ? SharedTierRecovery::forPools($this->pools, $writeToL1) : null;
    }

    #[\Override]
    public function assertOptionsCompatible(CacheOptions $options): void
    {
        parent::assertOptionsCompatible($options);
        foreach ($this->configurablePools() as $pool) {
            $pool->assertOptionsCompatible($options);
        }
    }

    #[\Override]
    public function assertStorageIdentityCompatible(string $storageIdentity): void
    {
        parent::assertStorageIdentityCompatible($storageIdentity);
        foreach ($this->configurablePools() as $pool) {
            $pool->assertStorageIdentityCompatible($storageIdentity);
        }
    }

    /** @internal */
    public function atomicAuthority(): ?AtomicCachePoolInterface
    {
        if (count($this->pools) !== 1) {
            return null;
        }
        $pool = $this->pools[0];

        return $pool instanceof AtomicCachePoolInterface
            && (!$pool instanceof ConditionalAtomicCachePoolInterface || $pool->supportsAtomicCache()) ? $pool : null;
    }

    /**
     * @internal
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     */
    public function bypassUpperTierReads(): void
    {
        ++$this->mutationVersion;
        $wasReadable = $this->l1Readable;
        $this->l1Readable = false;
        if ($this->sharedRecovery !== null) {
            $this->sharedRecovery->bypass();
            $this->l1Readable = $wasReadable;
        }
    }

    #[\Override]
    public function clear(): bool
    {
        return $this->mutate(function (): bool {
            $cleared = $this->applyToAllPools(static fn(InternalCachePoolInterface $pool): bool => $pool->clear());
            $this->clearDeferred();

            return $cleared;
        }, reconcile: true);
    }

    /**
     * @throws LogicException
     */
    #[\Override]
    public function configureOptions(CacheOptions $options): void
    {
        parent::configureOptions($options);
        $this->tierMetrics = $options->detailedMetrics ? $this->metrics : null;
        foreach ($this->configurablePools() as $pool) {
            $pool->configureOptions($options);
        }
    }

    /**
     * @throws LogicException
     */
    #[\Override]
    public function configureStorageIdentity(string $storageIdentity): void
    {
        parent::configureStorageIdentity($storageIdentity);
        foreach ($this->configurablePools() as $pool) {
            $pool->configureStorageIdentity($storageIdentity);
        }
    }

    #[\Override]
    public function deleteItem(string $key): bool
    {
        $this->discardDeferredKey($key);

        return $this->mutate(fn(): bool => $this->applyToAllPools(
            static fn(InternalCachePoolInterface $pool): bool => $pool->deleteItem($key),
        ));
    }

    /** @param array<array-key, string> $keys */
    #[\Override]
    public function deleteItems(array $keys): bool
    {
        $this->discardDeferredKeys($keys);

        return $this->mutate(fn(): bool => $this->applyToAllPools(
            static fn(InternalCachePoolInterface $pool): bool => $pool->deleteItems($keys),
        ));
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function getItem(string $key): CacheItem
    {
        $pending = $this->deferredRead($key);
        if ($pending !== null) {
            return $pending;
        }

        $version = $this->mutationVersion;
        $generation = $this->sharedRecovery?->generation();
        foreach ($this->readablePools($generation) as $index => $pool) {
            $item = $pool->getItem($key);
            $hit = $item->isHit() && ($this->sharedRecovery?->permits($index, $item, $generation) ?? true);
            $this->tierMetrics?->increment(self::class, 'tier_' . $index . ($hit ? '_hits' : '_misses'));
            if (!$hit) {
                continue;
            }

            $copy = $this->copyAtomicItem($item);
            $this->sharedRecovery?->strip($copy);
            if ($index > 0 && $version === $this->mutationVersion) {
                $this->promote($index, $copy, $generation);
            }

            return $copy;
        }

        return $this->genericMiss($key);
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     */
    #[\Override]
    public function getTagGenerations(array $tags): array
    {
        return $this->pools[count($this->pools) - 1]->getTagGenerations($tags);
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     * @throws \RuntimeException
     */
    #[\Override]
    public function hasItem(string $key): bool
    {
        return $this->getItem($key)->isHit();
    }

    /**
     * @param list<string> $keys
     * @return array<string, CacheItem>
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function multiFetch(array $keys): array
    {
        $remaining = $keys;
        $results = [];
        $version = $this->mutationVersion;
        $generation = $this->sharedRecovery?->generation();
        foreach ($this->readablePools($generation) as $index => $pool) {
            if ($remaining === []) {
                break;
            }

            $fetched = $pool->multiFetch($remaining);
            [$hits, $remaining] = $this->extractHits($remaining, $fetched, $index, $generation);
            $this->tierMetrics?->increment(self::class, 'tier_' . $index . '_hits', count($hits));
            $this->tierMetrics?->increment(self::class, 'tier_' . $index . '_misses', count($remaining));
            $results += $hits;
            if ($index > 0 && $hits !== [] && $version === $this->mutationVersion) {
                $this->promote($index, $hits, $generation);
            }
        }

        $ordered = [];
        foreach ($keys as $key) {
            $ordered[$key] = $results[$key] ?? $this->genericMiss($key);
        }

        return $ordered;
    }

    /**
     * @internal
     * @throws LogicException
     * @throws CacheInvalidArgumentException
     */
    public function reconcileUpperTiers(): bool
    {
        return $this->mutate(
            $this->sharedRecovery !== null ? $this->sharedRecovery->reconcile(...) : $this->clearUpperTiers(...),
            reconcile: true,
        );
    }

    /** @internal Release the private first tier created by Cache::withRequestMemo(). */
    public function releaseRequestMemo(): void
    {
        $this->pools[0] = new NullCacheAdapter();
        $this->requestMemoReleased = true;
        ++$this->mutationVersion;
    }

    /** @param list<string> $tags */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        return $this->mutate(fn(): bool => $this->applyToAllPools(
            static fn(InternalCachePoolInterface $pool): bool => $pool->rotateTagGenerations($tags),
        ));
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        if (!$this->supportsItem($item)) {
            return false;
        }

        return $this->mutate(fn(): bool => $this->writeThrough($item));
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function saveItems(array $items): bool
    {
        if (!$this->supportsItems($items)) {
            return false;
        }

        return $this->mutate(fn(): bool => $this->writeThrough($items));
    }

    /** @param callable(InternalCachePoolInterface): bool $operation */
    private function applyToAllPools(callable $operation): bool
    {
        $success = true;
        foreach ($this->pools as $pool) {
            $success = $operation($pool) && $success;
        }

        return $success;
    }

    private function canReadGeneration(?string $generation): bool
    {
        return $this->canReadUpperTiers() && ($this->sharedRecovery === null || $generation !== null);
    }

    private function canReadUpperTiers(): bool
    {
        return $this->l1Readable && !$this->requestMemoReleased && $this->activeMutations === 0;
    }

    /** @throws LogicException */
    private function clearUpperTiers(): bool
    {
        $upperPools = array_slice($this->pools, 0, -1);
        if (in_array($this->pools[count($this->pools) - 1], $upperPools, true)) {
            throw new LogicException('Recovery requires upper cache pools that are separate from the authority.');
        }

        return array_all($upperPools, static fn(InternalCachePoolInterface $pool): bool => $pool->clear());
    }

    /** @return array<int, AbstractCacheAdapter> */
    private function configurablePools(): array
    {
        return array_filter($this->pools, static fn(InternalCachePoolInterface $pool): bool => $pool instanceof AbstractCacheAdapter);
    }

    /**
     * @param list<string> $wanted
     * @param array<string, CacheItemInterface> $fetched
     * @return array{array<string, CacheItem>, list<string>}
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    private function extractHits(array $wanted, array $fetched, int $index, ?string $generation): array
    {
        $hits = [];
        $misses = [];
        foreach ($wanted as $key) {
            $item = $fetched[$key] ?? null;
            if (!$item instanceof CacheItemInterface || !$item->isHit()
                || !($this->sharedRecovery?->permits($index, $item, $generation) ?? true)) {
                $misses[] = $key;

                continue;
            }
            $hits[$key] = $this->copyAtomicItem($item);
            $this->sharedRecovery?->strip($hits[$key]);
        }

        return [$hits, $misses];
    }

    /** @param callable(): bool $operation */
    private function mutate(callable $operation, bool $reconcile = false): bool
    {
        $wasReadable = $this->canReadUpperTiers();
        $version = ++$this->mutationVersion;
        ++$this->activeMutations;
        $success = false;

        try {
            return $success = $operation();
        } finally {
            --$this->activeMutations;
            $this->l1Readable = $this->mutationVersion === $version && $success && ($wasReadable || $reconcile);
        }
    }

    /**
     * @param CacheItem|array<string, CacheItem> $items
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    private function promote(int $tierIndex, CacheItem|array $items, ?string $generation): void
    {
        if (!$this->promoteOnRead || !$this->canReadGeneration($generation)) {
            return;
        }
        $version = $this->mutationVersion;
        if ($this->promoteKey !== null) {
            $items = $this->selectPromotions($items, $this->promoteKey);
            if ($items === [] || $version !== $this->mutationVersion) {
                return;
            }
        }
        $items = $this->sharedRecovery?->stamp($items, $generation) ?? $items;
        ++$this->activeMutations;
        $index = 0;
        $saved = false;

        try {
            do {
                if (!$this->savePromotion($index, $items)) {
                    return;
                }
                ++$index;
            } while ($index < $tierIndex && $version === $this->mutationVersion);
            $saved = true;
        } finally {
            --$this->activeMutations;
            $this->l1Readable = $saved && $version === $this->mutationVersion;
        }
    }

    /** @return array<int, InternalCachePoolInterface> */
    private function readablePools(?string $generation): array
    {
        if ($this->canReadGeneration($generation)) {
            return $this->pools;
        }

        return array_slice($this->pools, -1, 1, true);
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    private function saveIntoPool(int $index, array $items): bool
    {
        $pool = $this->pools[$index];
        $deadline = $this->tierWriteDeadline($index);
        $targets = [];
        foreach ($items as $item) {
            $targets["key:\0" . $item->getKey()] = $this->tierSaveTarget($pool, $item, $deadline);
        }

        return $pool->saveItems($targets);
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     */
    private function saveOneIntoPool(int $index, CacheItemInterface $item): bool
    {
        $pool = $this->pools[$index];

        return $pool->save($this->tierSaveTarget($pool, $item, $this->tierWriteDeadline($index)));
    }

    /**
     * @param CacheItem|array<string, CacheItem> $items
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    private function savePromotion(int $index, CacheItem|array $items): bool
    {
        $saved = $this->saveToPool($index, $items);
        $this->tierMetrics?->increment(
            self::class,
            'tier_' . $index . ($saved ? '_promoted_keys' : '_failed_promotion_keys'),
            is_array($items) ? count($items) : 1,
        );
        if ($saved && is_array($items)) {
            $this->metrics->increment(self::class, 'promotion_batch');
            $this->metrics->increment(self::class, 'promotion_keys', count($items));
        }

        return $saved;
    }

    /**
     * @param CacheItemInterface|array<string, CacheItemInterface> $items
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws CacheInvalidArgumentException
     */
    private function saveToPool(int $index, CacheItemInterface|array $items): bool
    {
        return is_array($items) ? $this->saveIntoPool($index, $items) : $this->saveOneIntoPool($index, $items);
    }

    /**
     * @param CacheItem|array<string, CacheItem> $items
     * @param Closure(string): bool $admit
     * @return CacheItem|array<string, CacheItem>
     */
    private function selectPromotions(CacheItem|array $items, Closure $admit): CacheItem|array
    {
        if ($this->selectingPromotions) {
            return [];
        }

        $this->selectingPromotions = true;

        try {
            return $items instanceof CacheItem
                ? ($admit($items->getKey()) ? $items : [])
                : array_filter($items, static fn(CacheItem $item): bool => $admit($item->getKey()));
        } finally {
            $this->selectingPromotions = false;
        }
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     */
    private function tierSaveTarget(
        InternalCachePoolInterface $pool,
        CacheItemInterface $item,
        ?int $deadline,
    ): CacheItemInterface {
        $target = $this->atomicTarget($pool, $item);
        if ($deadline !== null) {
            $expiry = $item instanceof CacheItem ? $item->expirationTimestamp() : null;
            $target->expiresAt(CachePayloadCodec::toDateTime(min($expiry ?? $deadline, $deadline)));
        }

        return $target;
    }

    /** @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException */
    private function tierWriteDeadline(int $index): ?int
    {
        $ttl = $this->upperTierTtlSeconds[$index] ?? null;

        return $ttl === null ? null : CacheInput::expiryTimestamp($ttl, time());
    }

    /**
     * @param CacheItemInterface|array<string, CacheItemInterface> $items
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws CacheInvalidArgumentException
     */
    private function writeThrough(CacheItemInterface|array $items): bool
    {
        $count = count($this->pools);
        $start = $this->writeToL1 || $count === 1 ? 0 : 1;
        $written = true;
        for ($index = $start; $index < $count; ++$index) {
            $written = $this->saveToPool($index, $items) && $written;
        }

        if ($start === 0) {
            return $written;
        }

        $keys = is_array($items)
            ? array_values(array_map(static fn(CacheItemInterface $item): string => $item->getKey(), $items))
            : [$items->getKey()];

        return $this->pools[0]->deleteItems($keys) && $written;
    }
}
