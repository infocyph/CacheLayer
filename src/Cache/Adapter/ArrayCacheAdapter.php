<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Cache\CacheRecord;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Psr\Cache\CacheItemInterface;

/**
 * @phpstan-type FencedReservation array{owner: string, deadline: float, tags: array<int|string, string>}
 * @psalm-type FencedReservation = array{owner: string, deadline: float, tags: array<int|string, string>}
 */
final class ArrayCacheAdapter extends AbstractCacheAdapter implements ConditionalAtomicCachePoolInterface, TagGenerationCacheInterface
{
    private const int MAX_ACTIVE_RESOLVERS = 128;

    private readonly ?BoundedArrayStore $boundedStore;

    private readonly string $ns;

    private int $activeResolvers = 0;

    private bool $codecCanYield = false;

    private bool $nativeScalarEncodingOptional = false;

    /** @var array<string, string|FencedReservation> */
    private array $store = [];

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    public function __construct(
        string $namespace = 'default',
        ?int $maxEntries = null,
        ?int $maxRetainedBytes = null,
        ?int $maxTagGenerations = null,
        private bool $nativeScalarReads = false,
        private readonly bool $lru = false,
    ) {
        if ($nativeScalarReads && ($maxEntries === null || $maxRetainedBytes !== null)) {
            throw new CacheInvalidArgumentException('Native scalar reads require an entry-only capacity budget.');
        }
        if (min($maxEntries ?? 1, $maxRetainedBytes ?? 1, $maxTagGenerations ?? 1) < 1) {
            throw new CacheInvalidArgumentException('Array cache capacity limits must be positive or null.');
        }
        $this->maxLocalTagGenerations = $maxTagGenerations;
        $this->ns = CacheInput::namespace($namespace);
        $this->boundedStore = $maxEntries === null && $maxRetainedBytes === null
            ? null
            : new BoundedArrayStore($maxEntries, $maxRetainedBytes);
        if ($lru && $this->boundedStore === null) {
            throw new CacheInvalidArgumentException('LRU requires an entry or encoded-byte capacity limit.');
        }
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
        $expiresAt = $this->atomicExpiry($replacement);
        if ($expiresAt === false) {
            return false;
        }

        $mapped = $this->map($key);
        $observed = $this->codecCanYield ? ($this->store[$mapped] ?? null) : null;
        $record = $this->atomicRecord($key, $mapped);
        if (!$record instanceof CacheRecord || $record->value !== $expected) {
            return false;
        }

        $blob = $this->encodeItem($replacement, $expiresAt);
        // A user-defined serialization callback can suspend or reenter the cache.
        if ($this->codecCanYield && (!$this->hasSameEntry($mapped, $observed)
            || !$this->localTagsAreCurrent($record->tags)
            || CachePayloadCodec::isExpired($record->expiresAt)
            || CachePayloadCodec::isExpired($expiresAt))) {
            return false;
        }
        $this->store[$mapped] = $blob;

        return true;
    }

    /**
     * @throws CacheBackendException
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
            $record->expiresAt,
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
        $expiresAt = $this->atomicExpiry($item);
        if ($expiresAt === false) {
            return false;
        }

        $mapped = $this->map($item->getKey());
        if ($this->atomicRecord($item->getKey(), $mapped) instanceof CacheRecord) {
            return false;
        }

        $blob = $this->encodeItem($item, $expiresAt);
        if ($this->codecCanYield && (is_string($this->store[$mapped] ?? null) || CachePayloadCodec::isExpired($expiresAt))) {
            return false;
        }
        $this->store[$mapped] = $blob;

        return true;
    }

    /**
     * @internal
     * @return array<string, int>
     */
    public function capacityMetrics(): array
    {
        return $this->boundedStore?->metrics() ?? ['retained_entries' => count($this->store), 'capacity_evictions' => 0];
    }

    #[\Override]
    public function clear(): bool
    {
        $this->store = [];
        $this->boundedStore?->clear();
        $this->resetLocalMetadata();
        $this->clearDeferred();

        return true;
    }

    /** @internal */
    #[\Override]
    public function configureOptions(CacheOptions $options): void
    {
        parent::configureOptions($options);
        $this->codecCanYield = $options->allowObjects || $options->allowClosures;
        $this->nativeScalarEncodingOptional = $options->maxPayloadBytes === null;
        $this->nativeScalarReads = $this->nativeScalarReads
            && $options->integrityKey === null && $options->compressionThreshold === null;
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

    /**
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function getItem(string $key): CacheItem
    {
        $pending = $this->deferredRead($key);
        if ($pending !== null) {
            return $pending;
        }

        $mapped = $this->map($key);
        $blob = $this->boundedStore?->get($mapped) ?? ($this->store[$mapped] ?? null);
        if ($blob instanceof CacheRecord) {
            return $this->readNativeScalar($key, $mapped, $blob);
        }
        if (is_string($blob)) {
            $record = $this->decodeStateRecord($blob, $key);
            if ($record instanceof CacheRecord) {
                if ($this->lru) {
                    $this->boundedStore?->touch($mapped, $blob);
                }

                return $this->genericItemFromRecord($key, $record);
            }
            if ($this->boundedStore !== null) {
                $this->boundedStore->removeIfUnchanged($mapped, $blob);
            } elseif (!$this->codecCanYield || $this->hasSameEntry($mapped, $blob)) {
                unset($this->store[$mapped]);
            }
        }

        return new CacheItem($this, $key);
    }

    /**
     * @internal
     * @param FencedReservation $reservation
     * @throws CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function publishFenced(CacheItem $item, array $reservation): void
    {
        $mapped = $this->map($item->getKey());
        if (!$this->ownsFencedReservation($mapped, $reservation)) {
            return;
        }

        $expiresAt = $item->expirationTimestamp();
        $blob = $this->encodeItem($item, $expiresAt);
        if ($this->ownsFencedReservation($mapped, $reservation)
            && !CachePayloadCodec::isExpired($expiresAt)
            && !$this->hasLiveDeferred($item->getKey())
            && $this->localTagsAreCurrent($reservation['tags'])) {
            $this->store[$mapped] = $blob;
        }
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     */
    #[\Override]
    public function readTagGenerations(array $tags): array
    {
        return $this->readLocalTagGenerations($tags);
    }

    /**
     * @internal
     * @param FencedReservation $reservation
     */
    public function releaseFenced(string $key, array $reservation): void
    {
        $mapped = $this->map($key);
        if ($this->hasSameEntry($mapped, $reservation)) {
            unset($this->store[$mapped]);
        }
        --$this->activeResolvers;
    }

    /**
     * @internal Uses the physical entry as the reservation. Removal or replacement revokes it.
     * @param list<string> $tags
     * @return FencedReservation
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    public function reserveFenced(string $key, array $tags): array
    {
        if ($this->boundedStore !== null) {
            throw new CacheInvalidArgumentException('Fenced resolution requires an array cache without entry eviction.');
        }
        $mapped = $this->map($key);
        $this->atomicRecord($key, $mapped);
        $current = $this->store[$mapped] ?? null;
        if (is_string($current)
            || (is_array($current) && $this->ownsFencedReservation($mapped, $current))
            || $this->activeResolvers >= self::MAX_ACTIVE_RESOLVERS) {
            throw new CacheBackendException('A cache resolver cannot reserve publication for this key.');
        }

        $generations = $this->getTagGenerations($tags);
        if (count($generations) !== count($tags)) {
            throw new CacheBackendException('A cache resolver cannot reserve all of its tag generations.');
        }
        $reservation = [
            'owner' => self::newGeneration(),
            'deadline' => (float) hrtime(true) / 1e9 + $this->options()->rememberLockLeaseSeconds,
            'tags' => $generations,
        ];
        $this->store[$mapped] = $reservation;
        ++$this->activeResolvers;

        return $reservation;
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        return $this->supportsItem($item) && $this->persist($item);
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

        $saved = true;
        foreach ($items as $item) {
            $saved = $this->persist($item);
            if (!$saved) {
                break;
            }
        }

        return $saved;
    }

    /** @param array<int|string, string> $generations */
    #[\Override]
    public function storeTagGenerations(array $generations): bool
    {
        return $this->storeLocalTagGenerations($generations);
    }

    #[\Override]
    public function supportsAtomicCache(): bool
    {
        return $this->boundedStore === null;
    }

    /** @param string|FencedReservation|null $entry */
    private static function entryIdentity(string|array|null $entry): string
    {
        return match (true) {
            is_array($entry) => serialize($entry),
            default => (string) $entry,
        };
    }

    /** @throws CacheInvalidArgumentException */
    private function atomicExpiry(CacheItemInterface $item): int|false|null
    {
        if (!$this->supportsAtomicCache() || !$this->supportsItem($item)) {
            return false;
        }

        $expiration = CachePayloadCodec::expirationFromItem($item);

        return $expiration['ttl'] !== null && $expiration['ttl'] <= 0 ? false : $expiration['expiresAt'];
    }

    /** @throws CacheBackendException */
    private function atomicRecord(string $key, string $mapped): ?CacheRecord
    {
        $blob = $this->store[$mapped] ?? null;
        if (!is_string($blob)) {
            return null;
        }

        $record = $this->decodeStateRecord($blob, $key);
        if ($this->codecCanYield && !$this->hasSameEntry($mapped, $blob)) {
            return null;
        }
        if (!$record instanceof CacheRecord || !$this->localTagsAreCurrent($record->tags)) {
            unset($this->store[$mapped]);

            return null;
        }

        return $record;
    }

    /** @param string|FencedReservation|null $expected */
    private function hasSameEntry(string $mapped, string|array|null $expected): bool
    {
        $current = $this->store[$mapped] ?? null;

        return get_debug_type($current) === get_debug_type($expected)
            && hash_equals(self::entryIdentity($current), self::entryIdentity($expected));
    }

    private function map(string $key): string
    {
        return $this->ns . ':d:' . $key;
    }

    /**
     * @param FencedReservation $reservation
     * @phpstan-impure
     */
    private function ownsFencedReservation(string $mapped, array $reservation): bool
    {
        return $this->hasSameEntry($mapped, $reservation) && (float) hrtime(true) / 1e9 < $reservation['deadline'];
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function persist(CacheItemInterface $item): bool
    {
        $expiration = CachePayloadCodec::expirationFromItem($item);
        $mapped = $this->map($item->getKey());
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            $this->removeRecord($mapped);

            return true;
        }

        $expiresAt = $expiration['expiresAt'];
        if ($this->boundedStore !== null) {
            return $this->boundedStore->save($mapped, $this->prepareBoundedRecord($item, $expiresAt), $expiresAt);
        }
        $this->store[$mapped] = $this->encodeItem($item, $expiresAt);

        return true;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function prepareBoundedRecord(CacheItemInterface $item, ?int $expiresAt): string|CacheRecord
    {
        $native = $this->nativeScalarReads && $item instanceof CacheItem && $item->getTagGenerations() === []
            ? $this->retainableScalar($item->get(), $expiresAt)
            : null;
        if ($native !== null && $this->nativeScalarEncodingOptional) {
            return $native;
        }

        $encoded = $this->encodeItem($item, $expiresAt);

        return $native ?? $encoded;
    }

    /**
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    private function readNativeScalar(string $key, string $mapped, CacheRecord $record): CacheItem
    {
        if (CachePayloadCodec::isExpired($record->expiresAt)) {
            $this->boundedStore?->remove($mapped);

            return new CacheItem($this, $key);
        }
        if ($this->lru) {
            $this->boundedStore?->touch($mapped, $record);
        }

        return $this->genericItemFromRecord($key, $record);
    }

    private function removeRecord(string $mapped): void
    {
        unset($this->store[$mapped]);
        $this->boundedStore?->remove($mapped);
    }

    private function retainableScalar(mixed $value, ?int $expiresAt): ?CacheRecord
    {
        return is_int($value) || is_string($value) || is_bool($value) || $value === null
            ? new CacheRecord($value, $expiresAt)
            : null;
    }
}
