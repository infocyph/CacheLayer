<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\CacheRecord;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Psr\Cache\CacheItemInterface;
use RuntimeException;
use Throwable;

final class MongoDbCacheAdapter extends AbstractCacheAdapter implements AtomicCachePoolInterface, TagGenerationCacheInterface
{
    private readonly string $ns;

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws RuntimeException
     */
    public function __construct(
        private readonly object $collection,
        string $namespace = 'default',
    ) {
        $this->ns = CacheInput::namespace($namespace);
        AdapterValueNormalizer::requireMongoAcknowledgements($collection);

        foreach (
            [
                'findOne',
                'findOneAndDelete',
                'find',
                'insertOne',
                'updateOne',
                'bulkWrite',
                'deleteOne',
                'deleteMany',
                'countDocuments',
            ] as $method
        ) {
            if (!method_exists($this->collection, $method)) {
                throw new RuntimeException(
                    sprintf('MongoDbCacheAdapter requires collection method `%s()`.', $method),
                );
            }
        }
    }

    /**
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    public static function fromClient(
        object $client,
        string $database = 'cachelayer',
        string $collection = 'entries',
        string $namespace = 'default',
    ): self {
        if (!method_exists($client, 'selectCollection')) {
            throw new RuntimeException('Mongo client must expose selectCollection().');
        }

        /** @var object $selected */
        $selected = $client->selectCollection($database, $collection);

        return new self($selected, $namespace);
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws RuntimeException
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

        $id = $this->mapData($key);
        $row = $this->readRow($id);
        if ($row === null) {
            return false;
        }

        $record = $this->recordFromRow($key, $row);
        if (!$record instanceof CacheRecord || $record->tags !== [] || $record->value !== $expected) {
            return false;
        }

        $result = $this->collection->updateOne(
            ['_id' => $id, 'payload' => $row['payload']],
            ['$set' => $this->atomicReplacement($replacement, $expiration['expiresAt'])],
        );

        return AdapterValueNormalizer::mongoWriteCount($result, 'getMatchedCount') === 1;
    }

    /** @throws Throwable */
    #[\Override]
    public function atomicGetAndDelete(string $key): CacheItemInterface
    {
        $this->discardDeferredKey($key);

        $id = $this->mapData($key);
        $row = $this->requiresValidRecords
            ? $this->readRow($id)
            : AdapterValueNormalizer::fromJsonOrArrayLike($this->callOne('findOneAndDelete', ['_id' => $id]));
        if ($row === null) {
            return $this->genericMiss($key);
        }
        $record = $this->decodeRow($key, $row);
        if ($record === null) {
            return $this->genericMiss($key);
        }
        if ($this->requiresValidRecords) {
            $deleted = AdapterValueNormalizer::mongoWriteCount(
                $this->callOne('deleteOne', ['_id' => $id, 'payload' => $row['payload']]),
                'getDeletedCount',
            );
            if ($deleted === 0) {
                return $this->genericMiss($key);
            }
        }

        return $this->tagSnapshotIsCurrent($record->tags)
            ? $this->genericItemFromRecord($key, $record)
            : $this->genericMiss($key);
    }

    /**
     * @throws Throwable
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

        $id = $this->mapData($item->getKey());
        $replacement = $this->atomicReplacement($item, $expiration['expiresAt']);
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            if ($this->tryAtomicInsert($id, $replacement)) {
                return true;
            }

            $replaced = $this->tryReplaceInvalidAtomic($item->getKey(), $id, $replacement);
            if ($replaced !== null) {
                return $replaced;
            }
        }

        return false;
    }

    #[\Override]
    public function clear(): bool
    {
        $this->collection->deleteMany(['ns' => $this->ns]);
        $this->clearDeferred();

        return true;
    }

    /**
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function deleteItem(string $key): bool
    {
        $this->discardDeferredKey($key);
        $this->callOne('deleteOne', ['_id' => $this->mapData($key)]);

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
        $keys = array_values($keys);
        if ($keys !== []) {
            $this->collection->deleteMany([
                '_id' => ['$in' => array_map($this->mapData(...), $keys)],
            ]);
        }

        return true;
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function getItem(string $key): CacheItem
    {
        $row = $this->readRow($this->mapData($key));

        return $this->genericFromStateBlob($key, $row === null ? null : ($this->binaryString($row['payload'] ?? null) ?? false));
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     * @throws RuntimeException
     * @throws Throwable
     */
    #[\Override]
    public function getTagGenerations(array $tags): array
    {
        $generations = $this->readTagGenerations($tags);
        foreach ($tags as $tag) {
            if (isset($generations[$tag])) {
                continue;
            }

            $this->initializeTagGeneration($tag);
        }

        $actual = $this->readTagGenerations($tags);
        foreach ($tags as $tag) {
            if (!isset($actual[$tag])) {
                throw new RuntimeException('Unable to initialize MongoDB tag generations.');
            }
        }

        return $actual;
    }

    /**
     * @param array $keys The keys argument.
     * @phpstan-param list<string> $keys
     * @phpstan-return array<string, CacheItem>
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function multiFetch(array $keys): array
    {
        $ids = array_map($this->mapData(...), $keys);
        $documents = $keys === [] ? [] : $this->collection->find(['_id' => ['$in' => $ids]]);
        if (!is_iterable($documents)) {
            throw new RuntimeException('MongoDB find() must return an iterable result.');
        }
        $byId = [];
        foreach ($documents as $document) {
            $row = AdapterValueNormalizer::fromJsonOrArrayLike($document) ?? [];
            if (!is_string($row['_id'] ?? null)) {
                continue;
            }
            $byId[$row['_id']] = $row;
        }

        $items = [];
        foreach ($keys as $key) {
            $row = $byId[$this->mapData($key)] ?? null;
            $items[$key] = $this->genericFromStateBlob($key, $row === null ? null : ($this->binaryString($row['payload'] ?? null) ?? false));
        }

        return $items;
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     * @throws RuntimeException
     */
    #[\Override]
    public function readTagGenerations(array $tags): array
    {
        if ($tags === []) {
            return [];
        }
        $documents = $this->collection->find([
            '_id' => ['$in' => array_map($this->mapTag(...), $tags)],
        ]);
        if (!is_iterable($documents)) {
            throw new RuntimeException('MongoDB find() must return an iterable result.');
        }
        $generations = [];
        foreach ($documents as $document) {
            $row = AdapterValueNormalizer::fromJsonOrArrayLike($document);
            $tag = $row['tag'] ?? null;
            $generation = self::normalizeGeneration($row['generation'] ?? null);
            if (is_string($tag) && $generation !== null) {
                $generations[$tag] = $generation;
            }
        }

        return $generations;
    }

    /** @param list<string> $tags */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        return $this->storeTagGenerations(self::newTagGenerations($tags));
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        return $this->saveEncoded($item, function (CacheItemInterface $saveItem, array $expires): bool {
            $this->collection->updateOne(
                ['_id' => $this->mapData($saveItem->getKey())],
                [
                    '$set' => [
                        'ns' => $this->ns,
                        'kind' => 'data',
                        'payload' => $this->binaryValue($this->encodeItem($saveItem, $expires['expiresAt'])),
                        'expires' => $expires['expiresAt'],
                    ],
                ],
                ['upsert' => true],
            );

            return true;
        });
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function saveItems(array $items): bool
    {
        $operations = [];
        $expired = [];
        foreach ($items as $item) {
            if (!$this->supportsItem($item)) {
                return false;
            }
            $expiration = CachePayloadCodec::expirationFromItem($item);
            if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
                $expired[] = $item->getKey();

                continue;
            }
            $operations[] = ['updateOne' => [
                ['_id' => $this->mapData($item->getKey())],
                ['$set' => [
                    'ns' => $this->ns,
                    'kind' => 'data',
                    'payload' => $this->binaryValue($this->encodeItem($item, $expiration['expiresAt'])),
                    'expires' => $expiration['expiresAt'],
                ]],
                ['upsert' => true],
            ]];
        }
        $this->deleteItems($expired);
        if ($operations !== []) {
            $this->collection->bulkWrite($operations, ['ordered' => false]);
        }

        return true;
    }

    /** @param array<int|string, string> $generations */
    #[\Override]
    public function storeTagGenerations(array $generations): bool
    {
        $operations = [];
        foreach ($generations as $tag => $generation) {
            $tag = (string) $tag;
            if (!self::isGeneration($generation)) {
                return false;
            }
            $operations[] = ['updateOne' => [
                ['_id' => $this->mapTag($tag)],
                [
                    '$set' => [
                        'ns' => $this->ns,
                        'kind' => 'metadata',
                        'tag' => $tag,
                        'generation' => strtolower($generation),
                    ],
                ],
                ['upsert' => true],
            ]];
        }
        if ($operations !== []) {
            $this->collection->bulkWrite($operations, ['ordered' => false]);
        }

        return true;
    }

    /**
     * @return array{ns:string, kind:string, payload:mixed, expires:int|null}
     * @throws \InvalidArgumentException
     * @throws RuntimeException
     */
    private function atomicReplacement(CacheItemInterface $item, ?int $expiresAt): array
    {
        return [
            'ns' => $this->ns,
            'kind' => 'data',
            'payload' => $this->binaryValue($this->encodeItem($item, $expiresAt)),
            'expires' => $expiresAt,
        ];
    }

    private function binaryString(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (!is_object($value) || !is_callable([$value, 'getData'])) {
            return null;
        }
        $data = $value->getData();

        return is_string($data) ? $data : null;
    }

    private function binaryValue(string $value): mixed
    {
        if (class_exists(\MongoDB\BSON\Binary::class)) {
            return new \MongoDB\BSON\Binary($value, \MongoDB\BSON\Binary::TYPE_GENERIC);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $filter
     * @throws RuntimeException
     */
    private function callOne(string $method, array $filter): mixed
    {
        $operation = [$this->collection, $method];
        if (!is_callable($operation)) {
            throw new RuntimeException('MongoDB collection does not expose the required single-record operation.');
        }

        return $operation($filter);
    }

    /**
     * @param array<string, mixed> $row
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     */
    private function decodeRow(string $key, array $row): ?CacheRecord
    {
        return $this->decodeStateRecord($this->binaryString($row['payload'] ?? null) ?? false, $key);
    }

    /**
     * @throws Throwable
     */
    private function initializeTagGeneration(string $tag): void
    {
        $candidate = self::newGeneration();

        try {
            $this->collection->updateOne(
                ['_id' => $this->mapTag($tag)],
                [
                    '$setOnInsert' => [
                        'ns' => $this->ns,
                        'kind' => 'metadata',
                        'tag' => $tag,
                        'generation' => $candidate,
                    ],
                ],
                ['upsert' => true],
            );
        } catch (Throwable $failure) {
            if (!$this->isDuplicateKeyFailure($failure)) {
                throw $failure;
            }
        }
    }

    private function isDuplicateKeyFailure(Throwable $failure): bool
    {
        return in_array(AdapterValueNormalizer::intOrZero($failure->getCode()), [11000, 11001, 12582], true)
            || str_contains($failure->getMessage(), 'E11000 duplicate key');
    }

    private function mapData(string $key): string
    {
        return $this->ns . ':d:' . $key;
    }

    private function mapTag(string $tag): string
    {
        return $this->ns . ':m:tag:' . $tag;
    }

    /**
     * @return array<string, mixed>|null
     * @throws RuntimeException
     */
    private function readRow(string $id): ?array
    {
        return AdapterValueNormalizer::fromJsonOrArrayLike($this->callOne('findOne', ['_id' => $id]));
    }

    /**
     * @param array<string, mixed> $row
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     */
    private function recordFromRow(string $key, array $row): ?CacheRecord
    {
        $record = $this->decodeRow($key, $row);
        if (!$record instanceof CacheRecord || !$this->tagSnapshotIsCurrent($record->tags)) {
            return null;
        }

        return $record;
    }

    /**
     * @param array{ns:string, kind:string, payload:mixed, expires:int|null} $replacement
     * @throws Throwable
     */
    private function tryAtomicInsert(string $id, array $replacement): bool
    {
        try {
            $result = $this->collection->insertOne(['_id' => $id, ...$replacement]);
            if (AdapterValueNormalizer::mongoWriteCount($result, 'getInsertedCount') !== 1) {
                throw new RuntimeException('MongoDB atomic insert was not confirmed.');
            }

            return true;
        } catch (Throwable $failure) {
            if (!$this->isDuplicateKeyFailure($failure)) {
                throw $failure;
            }

            return false;
        }
    }

    /**
     * @param array{ns:string, kind:string, payload:mixed, expires:int|null} $replacement
     * @return bool|null True when replaced, false when a live/non-replaceable value exists, null on a race retry.
     * @throws RuntimeException
     */
    private function tryReplaceInvalidAtomic(string $key, string $id, array $replacement): ?bool
    {
        $row = $this->readRow($id);
        if (!is_array($row)) {
            return null;
        }
        if ($this->recordFromRow($key, $row) instanceof CacheRecord || !array_key_exists('payload', $row)) {
            return false;
        }

        $result = $this->collection->updateOne(
            ['_id' => $id, 'payload' => $row['payload']],
            ['$set' => $replacement],
        );

        return AdapterValueNormalizer::mongoWriteCount($result, 'getMatchedCount') > 0 ? true : null;
    }
}
