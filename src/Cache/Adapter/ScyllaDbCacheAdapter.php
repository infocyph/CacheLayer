<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Support\OptionalCassandra;
use Psr\Cache\CacheItemInterface;
use RuntimeException;
use Traversable;

final class ScyllaDbCacheAdapter extends AbstractCacheAdapter implements ConditionalAtomicCachePoolInterface, TagGenerationCacheInterface
{
    use ScyllaAtomicOperations;

    private const int BATCH_SIZE = 50;

    private readonly string $metadataTable;

    private readonly string $ns;

    private readonly string $qualifiedTable;

    /** @var array<string, mixed> */
    private array $preparedStatements = [];

    /**
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    public function __construct(
        private readonly object $session,
        string $keyspace = 'cachelayer',
        string $table = 'cachelayer_entries',
        string $namespace = 'default',
        private readonly int $bucketCount = 128,
        private readonly bool $atomicMode = false,
    ) {
        if (!$this->supportsSessionMethod('execute')) {
            throw new RuntimeException('ScyllaDbCacheAdapter requires session method `execute()`.');
        }

        $this->ns = CacheInput::namespace($namespace);
        $resolvedTable = self::validateIdentifier($table, 'table');
        $resolvedKeyspace = self::validateIdentifier($keyspace, 'keyspace');
        $this->qualifiedTable = $resolvedKeyspace . '.' . $resolvedTable;
        $this->metadataTable = $this->qualifiedTable . '_metadata';
        if ($bucketCount < 1 || $bucketCount > 1024) {
            throw new RuntimeException('ScyllaDB bucket count must be between 1 and 1024.');
        }

        $this->createSchemaIfMissing();
    }

    /**
     * @throws RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function clear(): bool
    {
        if ($this->atomicMode) {
            return $this->clearAtomicRows();
        }
        for ($bucket = 0; $bucket < $this->bucketCount; $bucket++) {
            $this->executeCql(
                "DELETE FROM {$this->qualifiedTable} WHERE ns = ? AND bucket = ?",
                [$this->ns, $bucket],
            );
            $this->executeCql(
                "DELETE FROM {$this->metadataTable} WHERE ns = ? AND bucket = ?",
                [$this->ns, $bucket],
            );
        }
        $this->clearDeferred();

        return true;
    }

    /**
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Throwable
     */
    #[\Override]
    public function deleteItem(string $key): bool
    {
        $this->discardDeferredKey($key);
        if ($this->atomicMode) {
            $this->atomicApplied("DELETE FROM {$this->qualifiedTable} WHERE ns = ? AND bucket = ? AND ckey = ? IF EXISTS", $this->atomicIdentity($key));

            return true;
        }
        $this->executeCql(
            "DELETE FROM {$this->qualifiedTable} WHERE ns = ? AND bucket = ? AND ckey = ?",
            [$this->ns, CacheInput::bucket($key, $this->bucketCount), $this->mapData($key)],
        );

        return true;
    }

    /**
     * @param array $keys The keys argument.
     * @phpstan-param array<array-key, string> $keys
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Throwable
     */
    #[\Override]
    public function deleteItems(array $keys): bool
    {
        $this->discardDeferredKeys($keys);
        $keys = array_values($keys);
        if ($this->atomicMode) {
            return array_all($keys, $this->deleteItem(...));
        }
        foreach ($this->bucketBatches($keys) as $bucket => $group) {
            $marks = implode(',', array_fill(0, count($group), '?'));
            $this->executeCql(
                "DELETE FROM {$this->qualifiedTable} WHERE ns = ? AND bucket = ? AND ckey IN ({$marks})",
                [$this->ns, $bucket, ...array_map($this->mapData(...), $group)],
            );
        }

        return true;
    }

    /**
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    #[\Override]
    public function getItem(string $key): CacheItem
    {
        $row = $this->firstRow(
            "SELECT payload, expires FROM {$this->qualifiedTable} WHERE ns = ? AND bucket = ? AND ckey = ? LIMIT 1",
            [$this->ns, CacheInput::bucket($key, $this->bucketCount), $this->mapData($key)],
        );

        if ($row === null) {
            return $this->genericMiss($key);
        }

        $expiresAt = AdapterValueNormalizer::scyllaExpiry($row['expires'] ?? null);
        if ($expiresAt !== null && $expiresAt <= time()) {
            return $this->genericMiss($key);
        }

        $payload = AdapterValueNormalizer::scyllaString($row['payload'] ?? null);

        return $this->genericFromStateBlob($key, $payload ?? false);
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     * @throws RuntimeException
     */
    #[\Override]
    public function getTagGenerations(array $tags): array
    {
        $generations = $this->readTagGenerations($tags);
        foreach ($tags as $tag) {
            if (isset($generations[$tag])) {
                continue;
            }

            $this->executeCql(
                "INSERT INTO {$this->metadataTable} (ns, bucket, tag, generation) "
                . 'VALUES (?, ?, ?, ?) IF NOT EXISTS',
                [$this->ns, CacheInput::bucket($tag, $this->bucketCount), $tag, self::newGeneration()],
            );
        }

        $actual = $this->readTagGenerations($tags);
        foreach ($tags as $tag) {
            if (!isset($actual[$tag])) {
                throw new RuntimeException('Unable to initialize ScyllaDB tag generation.');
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
        $items = [];
        foreach ($this->bucketBatches($keys) as $bucket => $group) {
            $items += $this->fetchBucketItems($bucket, $group);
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
        $generations = [];
        foreach ($this->bucketBatches($tags) as $bucket => $group) {
            $marks = implode(',', array_fill(0, count($group), '?'));
            $rows = $this->queryRows(
                "SELECT tag, generation FROM {$this->metadataTable} "
                . "WHERE ns = ? AND bucket = ? AND tag IN ({$marks})",
                [$this->ns, $bucket, ...$group],
            );
            foreach ($rows as $row) {
                $tag = AdapterValueNormalizer::scyllaString($row['tag'] ?? null);
                $generation = AdapterValueNormalizer::scyllaString($row['generation'] ?? null);
                $generation = self::normalizeGeneration($generation);
                if ($tag !== null && $generation !== null) {
                    $generations[$tag] = $generation;
                }
            }
        }

        return $generations;
    }

    /**
     * @param list<string> $tags
     * @throws RuntimeException
     */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        return $this->storeTagGenerations(self::newTagGenerations($tags));
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Throwable
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        if ($this->atomicMode) {
            return $this->saveAtomic($item);
        }

        return $this->saveEncoded($item, function (CacheItemInterface $saveItem, array $expires): bool {
            $cql = "INSERT INTO {$this->qualifiedTable} (ns, bucket, ckey, payload, expires) "
                . 'VALUES (?, ?, ?, ?, ?)';
            $arguments = [
                $this->ns,
                CacheInput::bucket($saveItem->getKey(), $this->bucketCount),
                $this->mapData($saveItem->getKey()),
                OptionalCassandra::blob($this->encodeItem($saveItem, $expires['expiresAt'])),
                OptionalCassandra::bigint($expires['expiresAt']),
            ];
            if ($expires['ttl'] !== null) {
                $cql .= ' USING TTL ?';
                $arguments[] = $expires['ttl'];
            }
            $this->executeCql($cql, $arguments);

            return true;
        });
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    #[\Override]
    public function saveItems(array $items): bool
    {
        if ($this->atomicMode) {
            return $this->supportsItems($items) && array_all($items, $this->saveAtomic(...));
        }
        $active = [];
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
            $active[CacheInput::bucket($item->getKey(), $this->bucketCount)][] = [
                $item,
                $expiration['expiresAt'],
                $expiration['ttl'],
            ];
        }
        if (!$this->deleteItems($expired)) {
            return false;
        }
        foreach ($active as $bucket => $group) {
            foreach (array_chunk($group, self::BATCH_SIZE) as $chunk) {
                $this->saveBucket($bucket, $chunk);
            }
        }

        return true;
    }

    /**
     * @param array<int|string, string> $generations
     * @throws RuntimeException
     */
    #[\Override]
    public function storeTagGenerations(array $generations): bool
    {
        foreach ($generations as $tag => $generation) {
            $tag = (string) $tag;
            if (!self::isGeneration($generation)) {
                return false;
            }
            $this->executeCql(
                "INSERT INTO {$this->metadataTable} (ns, bucket, tag, generation) VALUES (?, ?, ?, ?)",
                [$this->ns, CacheInput::bucket($tag, $this->bucketCount), $tag, strtolower($generation)],
            );
        }

        return true;
    }

    /**
     * @throws RuntimeException
     */
    private static function validateIdentifier(string $value, string $label): string
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $value)) {
            throw new RuntimeException(sprintf('Invalid ScyllaDB %s name `%s`.', $label, $value));
        }

        return $value;
    }

    /**
     * @param list<string> $keys
     * @return \Generator<int, list<string>>
     */
    private function bucketBatches(array $keys): \Generator
    {
        foreach (CacheInput::groupByBucket($keys, $this->bucketCount) as $bucket => $group) {
            foreach (array_chunk($group, self::BATCH_SIZE) as $batch) {
                yield $bucket => $batch;
            }
        }
    }

    /**
     * @param string $method The method argument.
     * @param array $arguments The arguments argument.
     * @phpstan-param array<int, mixed> $arguments
     * @throws RuntimeException
     */
    private function callSession(string $method, array $arguments): mixed
    {
        $callable = [$this->session, $method];
        if (!is_callable($callable)) {
            throw new RuntimeException(
                sprintf('ScyllaDbCacheAdapter requires session method `%s()`.', $method),
            );
        }

        return $callable(...$arguments);
    }

    /**
     * @throws RuntimeException
     */
    private function createSchemaIfMissing(): void
    {
        $this->executeCql(
            "CREATE TABLE IF NOT EXISTS {$this->qualifiedTable} (
                ns text,
                bucket int,
                ckey text,
                payload blob,
                expires bigint,
                PRIMARY KEY ((ns, bucket), ckey)
            )",
        );
        $this->executeCql(
            "CREATE TABLE IF NOT EXISTS {$this->metadataTable} (
                ns text,
                bucket int,
                tag text,
                generation text,
                PRIMARY KEY ((ns, bucket), tag)
            )",
        );
    }

    /**
     * @param string $cql The cql argument.
     * @param array $arguments The arguments argument.
     * @phpstan-param array<int, mixed> $arguments
     * @throws RuntimeException
     */
    private function executeCql(string $cql, array $arguments = []): mixed
    {
        $statement = $this->statementFor($cql);
        $options = $this->executionOptions($arguments, $cql);

        return $this->callSession('execute', [$statement, $options]);
    }

    /**
     * @param array $arguments The arguments argument.
     * @phpstan-param array<int, mixed> $arguments
     * @return array{arguments:array<int, mixed>,consistency?:int,serial_consistency?:int}
     */
    private function executionOptions(array $arguments, string $cql): array
    {
        return OptionalCassandra::executionOptions(
            $arguments,
            $this->atomicMode && str_starts_with($cql, 'SELECT'),
            $this->atomicMode && str_contains($cql, ' IF '),
        );
    }

    /**
     * @param list<string> $keys
     * @return array<string, CacheItem>
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    private function fetchBucketItems(int $bucket, array $keys): array
    {
        $marks = implode(',', array_fill(0, count($keys), '?'));
        $rows = $this->queryRows(
            "SELECT ckey, payload, expires FROM {$this->qualifiedTable} "
            . "WHERE ns = ? AND bucket = ? AND ckey IN ({$marks})",
            [$this->ns, $bucket, ...array_map($this->mapData(...), $keys)],
        );
        $byKey = [];
        foreach ($rows as $row) {
            $physical = AdapterValueNormalizer::scyllaString($row['ckey'] ?? null);
            if ($physical !== null) {
                $byKey[$physical] = $row;
            }
        }

        $items = [];
        foreach ($keys as $key) {
            $row = $byKey[$this->mapData($key)] ?? null;
            $items[$key] = $this->genericFromStateBlob($key, $row === null ? null : (AdapterValueNormalizer::scyllaString($row['payload'] ?? null) ?? false));
        }

        return $items;
    }

    /**
     * @param string $cql The cql argument.
     * @param array $arguments The arguments argument.
     * @phpstan-param array<int, mixed> $arguments
     * @phpstan-return array<string, mixed>|null
     * @throws RuntimeException
     */
    private function firstRow(string $cql, array $arguments = []): ?array
    {
        foreach ($this->queryRows($cql, $arguments) as $row) {
            return $row;
        }

        return null;
    }

    private function mapData(string $key): string
    {
        return 'd:' . $key;
    }

    /**
     * @param array $rows The rows argument.
     * @phpstan-param array<mixed, mixed> $rows
     * @phpstan-return array<int, array<string, mixed>>
     */
    private function normalizeRows(array $rows): array
    {
        $normalized = [];
        foreach ($rows as $row) {
            $assoc = AdapterValueNormalizer::fromJsonOrArrayLike($row);
            if ($assoc !== null) {
                $normalized[] = $assoc;
            }
        }

        return $normalized;
    }

    /**
     * @param string $cql The cql argument.
     * @param array $arguments The arguments argument.
     * @phpstan-param array<int, mixed> $arguments
     * @phpstan-return array<int, array<string, mixed>>
     * @throws RuntimeException
     */
    private function queryRows(string $cql, array $arguments = []): array
    {
        $result = $this->executeCql($cql, $arguments);

        if (is_array($result)) {
            return $this->normalizeRows($result);
        }

        if ($result instanceof Traversable) {
            return $this->normalizeRows(iterator_to_array($result));
        }

        if (is_object($result) && is_callable([$result, 'toArray'])) {
            $rows = $result->toArray();

            if (is_array($rows)) {
                return $this->normalizeRows($rows);
            }
        }

        if ($this->atomicMode) {
            throw new RuntimeException('ScyllaDB atomic query returned an invalid response.');
        }

        return [];
    }

    /**
     * @param list<array{0:CacheItemInterface, 1:int|null, 2:int|null}> $items
     * @throws \InvalidArgumentException
     * @throws RuntimeException
     */
    private function saveBucket(int $bucket, array $items): void
    {
        $inserts = [];
        $arguments = [];
        foreach ($items as [$item, $expiresAt, $ttl]) {
            $inserts[] = "INSERT INTO {$this->qualifiedTable} "
                . '(ns, bucket, ckey, payload, expires) VALUES (?, ?, ?, ?, ?)'
                . ($ttl === null ? ';' : ' USING TTL ?;');
            array_push(
                $arguments,
                $this->ns,
                $bucket,
                $this->mapData($item->getKey()),
                OptionalCassandra::blob($this->encodeItem($item, $expiresAt)),
                OptionalCassandra::bigint($expiresAt),
            );
            if ($ttl !== null) {
                $arguments[] = $ttl;
            }
        }
        $this->executeCql('BEGIN UNLOGGED BATCH ' . implode(' ', $inserts) . ' APPLY BATCH', $arguments);
    }

    /**
     * @throws RuntimeException
     */
    private function statementFor(string $cql): mixed
    {
        if ($this->supportsSessionMethod('prepare')) {
            if (!array_key_exists($cql, $this->preparedStatements)) {
                $this->preparedStatements[$cql] = $this->callSession('prepare', [$cql]);
            }

            return $this->preparedStatements[$cql];
        }

        return OptionalCassandra::simpleStatement($cql);
    }

    private function supportsSessionMethod(string $method): bool
    {
        return method_exists($this->session, $method) || is_callable([$this->session, $method]);
    }
}
