<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Cache\CacheRecord;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Psr\Cache\CacheItemInterface;

final class ArrayCacheAdapter extends AbstractCacheAdapter implements ConditionalAtomicCachePoolInterface, TagGenerationCacheInterface
{
    private readonly bool $evictsEntries;

    private readonly string $ns;

    private bool $codecCanYield = false;

    /** @var array<int|string, string> */
    private array $metadata = [];

    /** @var array<string, string> */
    private array $store = [];

    private int $storedBytes = 0;

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    public function __construct(
        string $namespace = 'default',
        private readonly ?int $maxEntries = null,
        private readonly ?int $maxRetainedBytes = null,
        private readonly ?int $maxTagGenerations = null,
    ) {
        foreach ([$maxEntries, $maxRetainedBytes, $maxTagGenerations] as $limit) {
            if ($limit !== null && $limit < 1) {
                throw new CacheInvalidArgumentException('Array cache capacity limits must be positive or null.');
            }
        }
        $this->ns = CacheInput::namespace($namespace);
        $this->evictsEntries = $maxEntries !== null || $maxRetainedBytes !== null;
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function atomicCompareAndSet(
        string $key,
        mixed $expected,
        CacheItemInterface $replacement,
    ): bool {
        if (!$this->supportsAtomicCache() || !$this->supportsItem($replacement)) {
            return false;
        }

        $expiration = CachePayloadCodec::expirationFromItem($replacement);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return false;
        }

        $mapped = $this->map($key);
        $observed = $this->codecCanYield ? ($this->store[$mapped] ?? null) : null;
        $record = $this->atomicRecord($key, $mapped);
        if (!$record instanceof CacheRecord || $record->value !== $expected) {
            return false;
        }

        $blob = $this->encodeItem($replacement, $expiration['expiresAt']);
        // A user-defined serialization callback can suspend or reenter the cache.
        if ($this->codecCanYield && (!$this->hasSameBlob($mapped, $observed)
            || !$this->recordTagsAreCurrent($record)
            || CachePayloadCodec::isExpired($record->expiresAt)
            || CachePayloadCodec::isExpired($expiration['expiresAt']))) {
            return false;
        }
        $this->store[$mapped] = $blob;

        return true;
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function atomicGetAndDelete(string $key): CacheItemInterface
    {
        if (!$this->supportsAtomicCache()) {
            return new CacheItem($this, $key);
        }

        $this->discardDeferredKey($key);

        $mapped = $this->map($key);
        $record = $this->atomicRecord($key, $mapped);
        if (!$record instanceof CacheRecord) {
            return new CacheItem($this, $key);
        }

        unset($this->store[$mapped]);

        return new CacheItem(
            $this,
            $key,
            $record->value,
            true,
            CachePayloadCodec::toDateTime($record->expiresAt),
            $record->tags,
        );
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function atomicSetIfAbsent(CacheItemInterface $item): bool
    {
        if (!$this->supportsAtomicCache() || !$this->supportsItem($item)) {
            return false;
        }

        $expiration = CachePayloadCodec::expirationFromItem($item);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return false;
        }

        $mapped = $this->map($item->getKey());
        if ($this->atomicRecord($item->getKey(), $mapped) instanceof CacheRecord) {
            return false;
        }

        $blob = $this->encodeItem($item, $expiration['expiresAt']);
        if ($this->codecCanYield && (isset($this->store[$mapped]) || CachePayloadCodec::isExpired($expiration['expiresAt']))) {
            return false;
        }
        $this->store[$mapped] = $blob;

        return true;
    }

    #[\Override]
    public function clear(): bool
    {
        $this->store = [];
        $this->storedBytes = 0;
        $this->metadata = [];
        $this->deferred = [];

        return true;
    }

    /** @internal */
    #[\Override]
    public function configureOptions(CacheOptions $options): void
    {
        parent::configureOptions($options);
        $this->codecCanYield = $options->allowObjects || $options->allowClosures;
    }

    #[\Override]
    public function deleteItem(string $key): bool
    {
        $this->discardDeferredKey($key);
        $this->removeRecord($this->map($key));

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
        foreach ($keys as $key) {
            $this->removeRecord($this->map($key));
        }

        return true;
    }

    #[\Override]
    public function getItem(string $key): CacheItem
    {
        $pending = $this->deferredRead($key);
        if ($pending !== null) {
            return $pending;
        }

        $mapped = $this->map($key);
        $blob = $this->store[$mapped] ?? null;
        if (is_string($blob)) {
            $record = $this->decodeRecordFromBlob($blob, $key);
            if ($record instanceof CacheRecord) {
                return $this->genericItemFromRecord($key, $record);
            }
            if (!$this->codecCanYield || $this->hasSameBlob($mapped, $blob)) {
                $this->removeRecord($mapped);
            }
        }

        return new CacheItem($this, $key);
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     */
    #[\Override]
    public function getTagGenerations(array $tags): array
    {
        if (!$this->hasTagCapacity($tags)) {
            return $this->readTagGenerations($tags);
        }

        $generations = [];
        foreach ($tags as $tag) {
            $generations[$tag] = $this->metadata[$tag] ??= self::newGeneration();
        }

        return $generations;
    }

    #[\Override]
    public function hasItem(string $key): bool
    {
        return $this->getItem($key)->isHit();
    }

    /**
     * @param array $keys The keys argument.
     * @phpstan-param list<string> $keys
     * @phpstan-return array<string, CacheItem>
     * @throws \Psr\Cache\InvalidArgumentException
     */
    #[\Override]
    public function multiFetch(array $keys): array
    {
        $items = [];
        foreach ($keys as $key) {
            $items[$key] = $this->getItem($key);
        }

        return $items;
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     */
    #[\Override]
    public function readTagGenerations(array $tags): array
    {
        return array_intersect_key($this->metadata, array_fill_keys($tags, true));
    }

    /** @param list<string> $tags */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        if (!$this->hasTagCapacity($tags)) {
            return false;
        }

        foreach ($tags as $tag) {
            $this->metadata[$tag] = self::newGeneration();
        }

        return true;
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        if (!$this->supportsItem($item)) {
            return false;
        }

        $expiration = CachePayloadCodec::expirationFromItem($item);
        $mapped = $this->map($item->getKey());
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            $this->removeRecord($mapped);

            return true;
        }

        $blob = $this->encodeItem($item, $expiration['expiresAt']);
        if ($this->evictsEntries) {
            return $this->storeBounded($mapped, $blob);
        }
        $this->store[$mapped] = $blob;

        return true;
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function saveItems(array $items): bool
    {
        if (!$this->supportsItems($items)) {
            return false;
        }

        foreach ($items as $item) {
            $expiration = CachePayloadCodec::expirationFromItem($item);
            $mapped = $this->map($item->getKey());
            if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
                $this->removeRecord($mapped);

                continue;
            }

            $blob = $this->encodeItem($item, $expiration['expiresAt']);
            if (!$this->evictsEntries) {
                $this->store[$mapped] = $blob;
            } elseif (!$this->storeBounded($mapped, $blob)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<int|string, string> $generations */
    #[\Override]
    public function storeTagGenerations(array $generations): bool
    {
        if ($this->maxTagGenerations !== null && !$this->hasTagCapacity(array_keys($generations))) {
            return false;
        }

        foreach ($generations as $tag => $generation) {
            $tag = (string) $tag;
            if (!self::isGeneration($generation)) {
                return false;
            }
            $this->metadata[$tag] = strtolower($generation);
        }

        return true;
    }

    #[\Override]
    public function supportsAtomicCache(): bool
    {
        return !$this->evictsEntries;
    }

    private function atomicRecord(string $key, string $mapped): ?CacheRecord
    {
        $blob = $this->store[$mapped] ?? null;
        if (!is_string($blob)) {
            return null;
        }

        $record = $this->decodeRecordFromBlob($blob, $key);
        if ($this->codecCanYield && !$this->hasSameBlob($mapped, $blob)) {
            return null;
        }
        if (!$record instanceof CacheRecord || !$this->recordTagsAreCurrent($record)) {
            unset($this->store[$mapped]);

            return null;
        }

        return $record;
    }

    private function hasSameBlob(string $mapped, ?string $expected): bool
    {
        return ($this->store[$mapped] ?? null) === $expected;
    }

    /** @param list<int|string> $tags */
    private function hasTagCapacity(array $tags): bool
    {
        return $this->maxTagGenerations === null
            || count(array_diff_key(array_fill_keys($tags, true), $this->metadata))
                <= $this->maxTagGenerations - count($this->metadata);
    }

    private function map(string $key): string
    {
        return $this->ns . ':d:' . $key;
    }

    private function recordTagsAreCurrent(CacheRecord $record): bool
    {
        foreach ($record->tags as $tag => $generation) {
            $tag = (string) $tag;
            if (($this->metadata[$tag] ?? null) !== $generation) {
                return false;
            }
        }

        return true;
    }

    private function removeRecord(string $mapped): void
    {
        if ($this->maxRetainedBytes !== null) {
            $this->storedBytes -= strlen($this->store[$mapped] ?? '');
        }
        unset($this->store[$mapped]);
    }

    private function storeBounded(string $mapped, string $blob): bool
    {
        $bytes = strlen($blob);
        if ($this->maxRetainedBytes !== null && $bytes > $this->maxRetainedBytes) {
            return false;
        }

        $this->removeRecord($mapped);
        while (($this->maxEntries !== null && count($this->store) >= $this->maxEntries)
            || ($this->maxRetainedBytes !== null && $bytes > $this->maxRetainedBytes - $this->storedBytes)) {
            $oldest = array_key_first($this->store);
            if ($oldest === null) {
                return false;
            }
            $this->removeRecord($oldest);
        }

        $this->store[$mapped] = $blob;
        if ($this->maxRetainedBytes !== null) {
            $this->storedBytes += $bytes;
        }

        return true;
    }
}
