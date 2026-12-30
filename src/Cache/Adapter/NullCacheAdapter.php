<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Psr\Cache\CacheItemInterface;

final class NullCacheAdapter extends AbstractCacheAdapter
{
    #[\Override]
    public function clear(): bool
    {
        $this->clearDeferred();

        return true;
    }

    #[\Override]
    public function deleteItem(string $key): bool
    {
        $this->discardDeferredKey($key);
        unset($key);

        return true;
    }

    /**
     * @param array $keys The keys argument.
     * @phpstan-param array<array-key, string> $keys
     */
    #[\Override]
    public function deleteItems(array $keys): bool
    {
        $this->discardDeferredKeys($keys);

        return true;
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function getItem(string $key): CacheItem
    {
        return $this->genericMiss($key);
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     */
    #[\Override]
    public function getTagGenerations(array $tags): array
    {
        return self::newTagGenerations($tags);
    }

    /** @param list<string> $tags */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        unset($tags);

        return true;
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        return $this->supportsItem($item);
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function saveItems(array $items): bool
    {
        return $this->supportsItems($items);
    }
}
