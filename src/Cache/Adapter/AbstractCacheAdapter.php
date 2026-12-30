<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheBatchResults;
use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Cache\CacheRecord;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Throwable;

abstract class AbstractCacheAdapter implements CacheItemPoolInterface, InternalCachePoolInterface
{
    use DeferredCacheWrites;

    protected ?int $maxLocalTagGenerations = null;

    protected bool $requiresValidRecords = false;

    protected bool $strictBackendErrors = false;

    private ?CachePayloadCodec $codec = null;

    /** @var array<int|string, string> */
    private array $localMetadata = [];

    private ?CacheOptions $options = null;

    private ?string $storageIdentity = null;

    public function __destruct()
    {
        if ($this->deferred === []) {
            return;
        }

        try {
            $this->commit();
        } catch (Throwable) {
        }
    }

    /** @param array<string, CacheItemInterface> $items */
    #[\Override]
    abstract public function saveItems(array $items): bool;

    /**
     * @internal
     * @throws \LogicException
     */
    public function assertOptionsCompatible(CacheOptions $options): void
    {
        if ($this->options === null && $this->deferred !== [] && $options->maxDeferredBytes !== null) {
            throw new \LogicException('Configure the deferred byte budget before queuing cache values.');
        }
        if ($this->options !== null && $this->options != $options) {
            throw new \LogicException('Cache options cannot change after the adapter is bound to a facade.');
        }
    }

    /**
     * @internal
     * @throws \LogicException
     */
    public function assertStorageIdentityCompatible(string $storageIdentity): void
    {
        if ($this->storageIdentity !== null && $this->storageIdentity !== $storageIdentity) {
            throw new \LogicException('Cache storage identity cannot change after the adapter is bound to a facade.');
        }
    }

    /**
     * @internal
     * @throws \LogicException
     */
    public function configureOptions(CacheOptions $options): void
    {
        $this->assertOptionsCompatible($options);
        $this->options ??= $options;
        $this->strictBackendErrors = !$options->failOpen;
        $this->requiresValidRecords = $this->strictBackendErrors && $options->integrityKey !== null;
    }

    /**
     * @internal
     * @throws \LogicException
     */
    public function configureStorageIdentity(string $storageIdentity): void
    {
        $this->assertStorageIdentityCompatible($storageIdentity);
        $this->storageIdentity ??= $storageIdentity;
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function createItem(string $key): CacheItemInterface
    {
        CacheInput::key($key);

        return new CacheItem($this, $key);
    }

    /**
     * @param array<array-key, string> $keys
     * @return array<string, CacheItemInterface>
     * @throws Throwable
     */
    #[\Override]
    public function getItems(array $keys = []): array
    {
        $keys = CacheInput::keys($keys);
        $items = $this->multiFetch($keys);

        foreach ($keys as $key) {
            $pending = $this->deferredRead($key);
            if ($pending !== null) {
                $items[$key] = $pending;
            } elseif (!isset($items[$key])) {
                $items[$key] = new CacheItem($this, $key);
            }
        }

        return $items;
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     */
    #[\Override]
    public function getTagGenerations(array $tags): array
    {
        if (!$this->hasLocalTagCapacity($tags)) {
            return $this->readLocalTagGenerations($tags);
        }

        $generations = [];
        foreach ($tags as $tag) {
            $generations[$tag] = $this->localMetadata[$tag] ??= self::newGeneration();
        }

        return $generations;
    }

    /**
     * @throws CacheBackendException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws Throwable
     */
    #[\Override]
    public function hasItem(string $key): bool
    {
        return $this->getItem($key)->isHit();
    }

    #[\Override]
    public function internalPersist(CacheItemInterface $item): bool
    {
        return $this->save($item);
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function internalQueue(CacheItemInterface $item): bool
    {
        return $this->saveDeferred($item);
    }

    /**
     * @param list<string> $keys
     * @return array<string, CacheItemInterface>
     * @throws Throwable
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

    /** @param list<string> $tags */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        if (!$this->hasLocalTagCapacity($tags)) {
            return false;
        }

        foreach ($tags as $tag) {
            $this->localMetadata[$tag] = self::newGeneration();
        }

        return true;
    }

    protected static function isGeneration(mixed $value): bool
    {
        return is_string($value) && strlen($value) === 32 && ctype_xdigit($value);
    }

    protected static function newGeneration(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     */
    protected static function newTagGenerations(array $tags): array
    {
        $generations = [];
        foreach ($tags as $tag) {
            $generations[$tag] = self::newGeneration();
        }

        return $generations;
    }

    protected static function normalizeGeneration(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) !== 32 || !ctype_xdigit($value)) {
            return null;
        }

        return strtolower($value);
    }

    protected function decodeRecordFromBase64(string $payload, ?string $key = null): ?CacheRecord
    {
        $blob = base64_decode($payload, true);

        return is_string($blob) ? $this->decodeRecordFromBlob($blob, $key) : null;
    }

    protected function decodeRecordFromBlob(string $blob, ?string $key = null): ?CacheRecord
    {
        $record = $this->payloadCodec()->decode($blob, $this->storageIdentity, $key);

        return $record !== null && !CachePayloadCodec::isExpired($record->expiresAt)
            ? $record
            : null;
    }

    /** @throws CacheBackendException */
    protected function decodeStateRecord(string|false $blob, ?string $key = null): ?CacheRecord
    {
        $record = $blob === false ? null : $this->payloadCodec()->decode($blob, $this->storageIdentity, $key);
        if ($record === null && $this->requiresValidRecords) {
            throw new CacheBackendException('The stored cache record was rejected.');
        }

        return $record !== null && !CachePayloadCodec::isExpired($record->expiresAt) ? $record : null;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    protected function encodeItem(
        CacheItemInterface $item,
        ?int $expiresAt,
        ?string $namespaceGeneration = null,
    ): string {
        $tags = $item instanceof CacheItem ? $item->getTagGenerations() : [];

        return $this->payloadCodec()->encode(
            $item->get(),
            $expiresAt,
            $tags,
            $namespaceGeneration,
            $this->storageIdentity,
            $item->getKey(),
        );
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     */
    protected function genericDeleteAndMiss(string $key): CacheItem
    {
        $this->deleteItem($key);

        return $this->genericMiss($key);
    }

    /**
     * @param callable(): bool $onInvalid
     * @throws CacheBackendException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    protected function genericFromBase64WithInvalidator(
        string $key,
        ?string $payload,
        callable $onInvalid,
    ): CacheItem {
        return $this->genericFromEncodedWithInvalidator(
            $key,
            $payload,
            $onInvalid,
            fn(string $encoded): ?CacheRecord => $this->decodeRecordFromBase64($encoded, $key),
        );
    }

    /**
     * @param callable(): bool $onInvalid
     * @throws CacheBackendException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    protected function genericFromBlobWithInvalidator(
        string $key,
        ?string $blob,
        callable $onInvalid,
    ): CacheItem {
        return $this->genericFromEncodedWithInvalidator(
            $key,
            $blob,
            $onInvalid,
            fn(string $encoded): ?CacheRecord => $this->decodeRecordFromBlob($encoded, $key),
        );
    }

    /**
     * @throws CacheBackendException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    protected function genericFromStateBlob(string $key, string|false|null $blob): CacheItem
    {
        $pending = $this->deferredRead($key);
        if ($pending !== null) {
            return $pending;
        }

        $record = $blob === null ? null : $this->decodeStateRecord($blob, $key);

        return $record === null ? $this->genericMiss($key) : $this->genericItemFromRecord($key, $record);
    }

    /**
     * @throws CacheBackendException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    protected function genericItemFromRecord(string $key, CacheRecord $record): CacheItem
    {
        $pending = $this->deferredRead($key);
        if ($pending !== null) {
            return $pending;
        }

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
     * @throws CacheBackendException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    protected function genericMiss(string $key): CacheItem
    {
        return $this->deferredRead($key) ?? new CacheItem($this, $key);
    }

    /** @param array<int|string, string> $tags */
    protected function localTagsAreCurrent(array $tags): bool
    {
        foreach ($tags as $tag => $generation) {
            $tag = (string) $tag;
            if (($this->localMetadata[$tag] ?? null) !== $generation) {
                return false;
            }
        }

        return true;
    }

    protected function options(): CacheOptions
    {
        return $this->options ??= new CacheOptions();
    }

    protected function ownsItem(CacheItemInterface $item): bool
    {
        return $item instanceof CacheItem && $item->belongsTo($this);
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     */
    protected function readLocalTagGenerations(array $tags): array
    {
        return array_intersect_key($this->localMetadata, array_fill_keys($tags, true));
    }

    protected function resetLocalMetadata(): void
    {
        $this->localMetadata = [];
    }

    /**
     * @param callable(CacheItemInterface, array{ttl:int|null, expiresAt:int|null}): bool $writer
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    protected function saveEncoded(CacheItemInterface $item, callable $writer): bool
    {
        if (!$this->supportsItem($item)) {
            return false;
        }

        $expiration = CachePayloadCodec::expirationFromItem($item);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return $this->deleteItem($item->getKey());
        }

        return $writer($item, $expiration);
    }

    /** @param array<int|string, string> $generations */
    protected function storeLocalTagGenerations(array $generations): bool
    {
        if (!$this->hasLocalTagCapacity(array_keys($generations))) {
            return false;
        }

        foreach ($generations as $tag => $generation) {
            $tag = (string) $tag;
            if (!self::isGeneration($generation)) {
                return false;
            }
            $this->localMetadata[$tag] = strtolower($generation);
        }

        return true;
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    protected function supportsItem(CacheItemInterface $item): bool
    {
        if (!$this->ownsItem($item)) {
            return false;
        }
        if (!$this->committing) {
            $this->discardDeferredKey($item->getKey());
        }

        return true;
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    protected function supportsItems(array $items): bool
    {
        foreach ($items as $item) {
            if (!$this->ownsItem($item)) {
                return false;
            }
        }
        if (!$this->committing) {
            foreach ($items as $item) {
                $this->discardDeferredKey($item->getKey());
            }
        }

        return true;
    }

    /**
     * @param array<int|string, string> $snapshot
     * @throws \RuntimeException
     * @throws Throwable
     */
    final protected function tagSnapshotIsCurrent(array $snapshot): bool
    {
        return $snapshot === [] || CacheBatchResults::tagSnapshotMatches(
            $snapshot,
            $this->getTagGenerations(array_map(strval(...), array_keys($snapshot))),
        );
    }

    /**
     * @throws CacheBackendException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    private function genericFromEncodedWithInvalidator(
        string $key,
        ?string $encoded,
        callable $onInvalid,
        callable $decoder,
    ): CacheItem {
        $pending = $this->deferredRead($key);
        if ($pending !== null) {
            return $pending;
        }
        if ($encoded === null) {
            return new CacheItem($this, $key);
        }

        $record = $decoder($encoded);
        if (!$record instanceof CacheRecord) {
            $onInvalid();

            return new CacheItem($this, $key);
        }

        return $this->genericItemFromRecord($key, $record);
    }

    /** @param list<int|string> $tags */
    private function hasLocalTagCapacity(array $tags): bool
    {
        return $this->maxLocalTagGenerations === null
            || count(array_diff_key(array_fill_keys($tags, true), $this->localMetadata))
                <= $this->maxLocalTagGenerations - count($this->localMetadata);
    }

    private function payloadCodec(): CachePayloadCodec
    {
        $this->options ??= new CacheOptions();

        return $this->codec ??= new CachePayloadCodec($this->options);
    }
}
