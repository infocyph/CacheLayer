<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Psr\Cache\CacheItemInterface;

/** @internal Shared recovery generations for bounded Array tiers backed by standalone Redis or Valkey. */
final readonly class SharedTierRecovery
{
    private const string TAG = "\0tier-recovery";

    private function __construct(private RedisCacheAdapter $authority) {}

    /**
     * @param list<InternalCachePoolInterface> $pools
     * @throws CacheInvalidArgumentException
     */
    public static function forPools(array $pools, bool $writeToL1): self
    {
        $upper = $pools[0] ?? null;
        $authority = $pools[1] ?? null;
        if ($writeToL1 || count($pools) !== 2 || !$upper instanceof ArrayCacheAdapter || $upper->supportsAtomicCache()
            || !$authority instanceof RedisCacheAdapter || !$authority->supportsFencedResolution()) {
            throw new CacheInvalidArgumentException(
                'Shared tier recovery requires a bounded Array upper tier, raw standalone Redis or Valkey, and writeToL1 disabled.',
            );
        }

        return new self($authority);
    }

    /**
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     */
    public function bypass(): void
    {
        if (!$this->authority->setTierRecoveryAvailable(false)) {
            throw new CacheBackendException('Unable to bypass shared upper tiers.');
        }
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     */
    public function generation(): ?string
    {
        return $this->authority->tierRecoveryGeneration();
    }

    public function permits(int $index, CacheItemInterface $item, ?string $generation): bool
    {
        return $index > 0 || ($generation !== null && $item instanceof CacheItem
            && ($item->getTagGenerations()[self::TAG] ?? null) === $generation);
    }

    /** @throws CacheInvalidArgumentException */
    public function reconcile(): bool
    {
        return $this->authority->setTierRecoveryAvailable(true);
    }

    /**
     * @param CacheItem|array<string, CacheItem> $items
     * @return CacheItem|array<string, CacheItem>
     */
    public function stamp(CacheItem|array $items, ?string $generation): CacheItem|array
    {
        if ($generation === null) {
            return $items;
        }

        return $items instanceof CacheItem
            ? self::stampItem($items, $generation)
            : array_map(static fn(CacheItem $item): CacheItem => self::stampItem($item, $generation), $items);
    }

    public function strip(CacheItem $item): void
    {
        $tags = $item->getTagGenerations();
        unset($tags[self::TAG]);
        $item->setTagGenerations($tags);
    }

    private static function stampItem(CacheItem $item, string $generation): CacheItem
    {
        return (clone $item)->setTagGenerations($item->getTagGenerations() + [self::TAG => $generation]);
    }
}
