<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Closure;
use Infocyph\CacheLayer\Cache\CacheBatchResults;
use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Psr\Cache\CacheItemInterface;
use WeakReference;

final class WeakMapCacheAdapter extends AbstractCacheAdapter implements AtomicCachePoolInterface
{
    private const int PRUNE_BATCH = 16;

    private const int SWEEP_INTERVAL = 8;

    private readonly bool $bounded;

    private readonly string $ns;

    private int $encodedBytes = 0;

    /** @var array<string, int> */
    private array $encodedExpirations = [];

    private int $mutation = 0;

    private int $operationsSinceSweep = 0;

    /** @var array<string, string> */
    private array $scalarStore = [];

    /** @var array<string, int|null> */
    private array $weakExpires = [];

    /** @var array<string, WeakReference<object>> */
    private array $weakRefs = [];

    /** @var array<string, array<int|string, string>> */
    private array $weakTags = [];

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    public function __construct(
        string $namespace = 'default',
        private readonly ?int $maxEntries = null,
        private readonly ?int $maxRetainedBytes = null,
    ) {
        if (min($maxEntries ?? 1, $maxRetainedBytes ?? 1) < 1) {
            throw new CacheInvalidArgumentException('WeakMap cache capacity limits must be positive or null.');
        }
        $this->ns = CacheInput::namespace($namespace);
        $this->bounded = $maxEntries !== null || $maxRetainedBytes !== null;
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function atomicCompareAndSet(
        string $key,
        mixed $expected,
        CacheItemInterface $replacement,
    ): bool {
        if (!$this->supportsItem($replacement)) {
            return false;
        }

        $expiration = CachePayloadCodec::expirationFromItem($replacement);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return false;
        }

        $mutation = $this->mutation;
        $current = $this->atomicItem($key);
        if (!$current->isHit() || $current->get() !== $expected || $this->mutation !== $mutation) {
            return false;
        }

        return $this->persistItem($replacement, $expiration, $mutation, $current);
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     */
    #[\Override]
    public function atomicGetAndDelete(string $key): CacheItemInterface
    {
        $this->discardDeferredKey($key);

        $mutation = $this->mutation;
        $current = $this->atomicItem($key);
        if (!$current->isHit() || $this->mutation !== $mutation) {
            return new CacheItem($this, $key);
        }

        $this->deleteItem($key);

        return $current;
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function atomicSetIfAbsent(CacheItemInterface $item): bool
    {
        if (!$this->supportsItem($item)) {
            return false;
        }

        $expiration = CachePayloadCodec::expirationFromItem($item);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return false;
        }

        $mutation = $this->mutation;
        if ($this->atomicItem($item->getKey())->isHit() || $this->mutation !== $mutation) {
            return false;
        }

        return $this->persistItem($item, $expiration, $mutation);
    }

    /**
     * @internal
     * @return array<string, int>
     */
    public function capacityMetrics(): array
    {
        $metrics = ['retained_entries' => count($this->scalarStore) + count($this->weakRefs)];
        if ($this->maxRetainedBytes !== null) {
            $metrics['retained_encoded_bytes'] = $this->encodedBytes;
        }

        return $metrics;
    }

    #[\Override]
    public function clear(): bool
    {
        ++$this->mutation;
        $this->scalarStore = [];
        $this->encodedExpirations = [];
        $this->encodedBytes = 0;
        $this->weakRefs = [];
        $this->weakExpires = [];
        $this->weakTags = [];
        $this->operationsSinceSweep = 0;
        $this->clearDeferred();
        $this->resetLocalMetadata();

        return true;
    }

    #[\Override]
    public function deleteItem(string $key): bool
    {
        ++$this->mutation;
        $this->discardDeferredKey($key);
        $mapped = $this->map($key);
        $this->removeEncoded($mapped);
        unset($this->weakRefs[$mapped], $this->weakExpires[$mapped], $this->weakTags[$mapped]);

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
            $this->deleteItem($key);
        }

        return true;
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function getItem(string $key): CacheItem
    {
        $this->prunePeriodically();
        $mapped = $this->map($key);

        if (isset($this->weakRefs[$mapped])) {
            $ref = $this->weakRefs[$mapped];
            $obj = $ref->get();
            $exp = $this->weakExpires[$mapped] ?? null;

            if (is_object($obj) && !CachePayloadCodec::isExpired($exp)) {
                return new CacheItem(
                    $this,
                    $key,
                    $obj,
                    true,
                    $exp,
                    $this->weakTags[$mapped] ?? [],
                );
            }

            unset($this->weakRefs[$mapped], $this->weakExpires[$mapped], $this->weakTags[$mapped]);
        }

        if (!isset($this->scalarStore[$mapped])) {
            return $this->genericMiss($key);
        }

        $blob = $this->scalarStore[$mapped];

        return $this->genericFromBlobWithInvalidator(
            $key,
            $blob,
            fn(): bool => $this->discardObservedScalar($mapped, $blob),
        );
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     * @throws CacheInvalidArgumentException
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
     */
    #[\Override]
    public function multiFetch(array $keys): array
    {
        $this->prunePeriodically();
        $items = [];
        $staleScalar = [];
        foreach ($keys as $key) {
            $mapped = $this->map($key);
            $object = ($this->weakRefs[$mapped] ?? null)?->get();
            $expiresAt = $this->weakExpires[$mapped] ?? null;
            if (is_object($object) && !CachePayloadCodec::isExpired($expiresAt)) {
                $items[$key] = new CacheItem(
                    $this,
                    $key,
                    $object,
                    true,
                    $expiresAt,
                    $this->weakTags[$mapped] ?? [],
                );

                continue;
            }
            $blob = $this->scalarStore[$mapped] ?? null;
            $record = is_string($blob) ? $this->decodeRecordFromBlob($blob, $key) : null;
            $items[$key] = $record === null
                ? $this->genericMiss($key)
                : $this->genericItemFromRecord($key, $record);
            if ($blob !== null && $record === null) {
                $staleScalar[$mapped] = $blob;
            }
        }
        foreach ($staleScalar as $mapped => $blob) {
            $this->discardObservedScalar($mapped, $blob);
        }

        return $items;
    }

    /** @param list<string> $tags */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        ++$this->mutation;

        return parent::rotateTagGenerations($tags);
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        return $this->saveEncoded($item, $this->persistItem(...));
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws \Psr\Cache\InvalidArgumentException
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
            $expires = CachePayloadCodec::expirationFromItem($item);
            if ($expires['ttl'] !== null && $expires['ttl'] <= 0) {
                $this->deleteItem($item->getKey());

                continue;
            }

            if (!$this->persistItem($item, $expires)) {
                return false;
            }
        }

        return true;
    }

    private function accountForEncodedSize(string $mapped, int $size): bool
    {
        if ($this->maxRetainedBytes === null) {
            return true;
        }
        $available = $this->maxRetainedBytes - $this->encodedBytes + strlen($this->scalarStore[$mapped] ?? '');
        if ($size > $available) {
            $this->pruneExpiredEncoded();
            $available = $this->maxRetainedBytes - $this->encodedBytes + strlen($this->scalarStore[$mapped] ?? '');
        }
        if ($size > $available) {
            return false;
        }
        $this->encodedBytes = $this->maxRetainedBytes - $available + $size;

        return true;
    }

    private function admitsEncoded(string $mapped, int $size, ?int $expiresAt): bool
    {
        if (!$this->admitsEntry($mapped) || !$this->accountForEncodedSize($mapped, $size)) {
            return false;
        }
        if ($expiresAt !== null) {
            $this->encodedExpirations[$mapped] = $expiresAt;
        } else {
            unset($this->encodedExpirations[$mapped]);
        }

        return true;
    }

    private function admitsEntry(string $mapped): bool
    {
        if ($this->maxEntries === null || isset($this->scalarStore[$mapped]) || isset($this->weakRefs[$mapped])) {
            return true;
        }
        if (count($this->weakRefs) + count($this->scalarStore) < $this->maxEntries) {
            return true;
        }
        $this->pruneCollected();
        $this->pruneExpiredEncoded();

        return count($this->weakRefs) + count($this->scalarStore) < $this->maxEntries;
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     */
    private function atomicItem(string $key): CacheItem
    {
        $item = $this->getItem($key);
        $tags = $item->getTagGenerations();
        if ($tags === [] || CacheBatchResults::tagSnapshotMatches(
            $tags,
            $this->getTagGenerations(array_map(strval(...), array_keys($tags))),
        )) {
            return $item;
        }

        return new CacheItem($this, $key);
    }

    private function discardObservedScalar(string $mapped, string $blob): bool
    {
        if (($this->scalarStore[$mapped] ?? null) === $blob) {
            $this->removeEncoded($mapped);
        }

        return true;
    }

    private function map(string $key): string
    {
        return $this->ns . ':d:' . $key;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function persistEncoded(
        CacheItemInterface $item,
        string $mapped,
        ?int $expiresAt,
        ?int $expectedMutation,
        ?CacheItem $expectedHit,
    ): bool {
        $blob = $this->encodeItem($item, $expiresAt);
        if ($expectedMutation !== null && ($this->mutation !== $expectedMutation
            || $expectedHit?->isHit() === false || CachePayloadCodec::isExpired($expiresAt))) {
            return false;
        }
        if ($this->bounded && !$this->admitsEncoded($mapped, strlen($blob), $expiresAt)) {
            return false;
        }
        unset($this->weakRefs[$mapped], $this->weakExpires[$mapped], $this->weakTags[$mapped]);
        $this->scalarStore[$mapped] = $blob;
        ++$this->mutation;

        return true;
    }

    /**
     * @param array{ttl:int|null, expiresAt:int|null} $expires
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function persistItem(
        CacheItemInterface $item,
        array $expires,
        ?int $expectedMutation = null,
        ?CacheItem $expectedHit = null,
    ): bool {
        $mapped = $this->map($item->getKey());
        $value = $item->get();

        return is_object($value)
            ? $this->persistWeak($item, $mapped, $value, $expires['expiresAt'])
            : $this->persistEncoded($item, $mapped, $expires['expiresAt'], $expectedMutation, $expectedHit);
    }

    private function persistWeak(CacheItemInterface $item, string $mapped, object $value, ?int $expiresAt): bool
    {
        $options = $this->options();
        $allowed = $value instanceof Closure ? $options->allowClosures : $options->allowObjects;
        if (!$allowed || ($this->maxEntries !== null && !$this->admitsEntry($mapped))) {
            return false;
        }
        if (!isset($this->weakRefs[$mapped])) {
            $this->prunePeriodically();
        }
        $this->weakRefs[$mapped] = WeakReference::create($value);
        $this->weakExpires[$mapped] = $expiresAt;
        $this->weakTags[$mapped] = $item instanceof CacheItem ? $item->getTagGenerations() : [];
        if (isset($this->scalarStore[$mapped])) {
            $this->removeEncoded($mapped);
        }
        ++$this->mutation;

        return true;
    }

    private function pruneCollected(): void
    {
        $this->operationsSinceSweep = 0;
        if (key($this->weakRefs) === null) {
            reset($this->weakRefs);
        }
        $mapped = key($this->weakRefs);

        for ($remaining = self::PRUNE_BATCH; $mapped !== null && $remaining > 0; --$remaining) {
            // Advance before removing the current entry so later calls resume at the next one.
            $ref = $this->weakRefs[$mapped];
            next($this->weakRefs);
            if ($ref->get() === null || CachePayloadCodec::isExpired($this->weakExpires[$mapped] ?? null)) {
                unset($this->weakRefs[$mapped], $this->weakExpires[$mapped], $this->weakTags[$mapped]);
            }
            $mapped = key($this->weakRefs);
        }
    }

    private function pruneExpiredEncoded(): void
    {
        if (key($this->encodedExpirations) === null) {
            reset($this->encodedExpirations);
        }
        $now = time();
        $mapped = key($this->encodedExpirations);
        for ($remaining = self::PRUNE_BATCH; $mapped !== null && $remaining > 0; --$remaining) {
            $expiresAt = $this->encodedExpirations[$mapped];
            next($this->encodedExpirations);
            if ($expiresAt <= $now) {
                $this->removeEncoded($mapped);
            }
            $mapped = key($this->encodedExpirations);
        }
    }

    private function prunePeriodically(): void
    {
        if ($this->weakRefs !== [] && ++$this->operationsSinceSweep === self::SWEEP_INTERVAL) {
            $this->pruneCollected();
        }
    }

    private function removeEncoded(string $mapped): void
    {
        if ($this->maxRetainedBytes !== null) {
            $this->encodedBytes -= strlen($this->scalarStore[$mapped] ?? '');
        }
        unset($this->scalarStore[$mapped], $this->encodedExpirations[$mapped]);
    }
}
