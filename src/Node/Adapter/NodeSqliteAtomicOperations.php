<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Node\Adapter;

use Infocyph\CacheLayer\Cache\Adapter\AdapterValueNormalizer;

use Infocyph\CacheLayer\Cache\Adapter\ArrayCacheAdapter;
use Infocyph\CacheLayer\Cache\Adapter\CachePayloadCodec;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Node\Exception\NodeCacheStorageException;
use PDOException;
use PDOStatement;
use Psr\Cache\CacheItemInterface;
use Throwable;

/**
 * @internal Native node SQLite read-modify-write operations.
 * @phpstan-import-type FencedReservation from ArrayCacheAdapter
 * @psalm-import-type FencedReservation from ArrayCacheAdapter
 */
trait NodeSqliteAtomicOperations
{
    private const string FENCE_CLOCK = "((julianday('now') - 2440587.5) * 86400.0)";

    private const string FENCE_PREFIX = 'node-resolver:';

    private int $activeFences = 0;

    /**
     * @throws Throwable
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws NodeCacheStorageException
     */
    public function atomicCompareAndSet(string $key, mixed $expected, CacheItemInterface $replacement): bool
    {
        if (!$this->supportsItem($replacement) || $replacement->getKey() !== $key) {
            return false;
        }
        $expiration = CachePayloadCodec::expirationFromItem($replacement);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return false;
        }

        return $this->atomicTransaction(function () use ($key, $expected, $replacement): bool {
            $current = $this->getItem($key);
            if (!$current->isHit() || $current->get() !== $expected || !$this->atomicTagsCurrent($current->getTagGenerations())) {
                return false;
            }

            return $this->save($replacement);
        });
    }

    /**
     * @throws Throwable
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws NodeCacheStorageException
     */
    public function atomicGetAndDelete(string $key): CacheItemInterface
    {
        $this->discardDeferredKey($key);

        return $this->atomicTransaction(function () use ($key): CacheItemInterface {
            $current = $this->getItem($key);
            if (!$this->deleteItem($key)) {
                throw new NodeCacheStorageException('Unable to consume node SQLite cache entry.');
            }

            return $current->isHit() && $this->atomicTagsCurrent($current->getTagGenerations()) ? $current : $this->genericMiss($key);
        });
    }

    /**
     * @throws Throwable
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws NodeCacheStorageException
     */
    public function atomicSetIfAbsent(CacheItemInterface $item): bool
    {
        if (!$this->supportsItem($item)) {
            return false;
        }
        $expiration = CachePayloadCodec::expirationFromItem($item);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return false;
        }

        return $this->atomicTransaction(function () use ($item): bool {
            $current = $this->getItem($item->getKey());
            if ($current->isHit() && $this->atomicTagsCurrent($current->getTagGenerations())) {
                return false;
            }

            return $this->save($item);
        });
    }

    /**
     * @internal
     * @phpstan-param FencedReservation $reservation
     * @psalm-param FencedReservation $reservation
     * @throws Throwable
     */
    public function publishFenced(CacheItem $item, array $reservation): void
    {
        $expiry = $item->expirationTimestamp();
        $payload = $this->encodeItem($item, $expiry);
        $this->atomicTransaction(function () use ($item, $reservation, $expiry, $payload): void {
            if (CachePayloadCodec::isExpired($expiry) || !$this->atomicTagsCurrent($reservation['tags'])) {
                return;
            }
            $this->fencedStatement(
                'UPDATE ' . self::TABLE . ' SET payload = CAST(:payload AS BLOB), expires_at = :expiry '
                . 'WHERE namespace = :namespace AND cache_key = :key AND payload = CAST(:owner AS BLOB) '
                . 'AND expires_at > ' . self::FENCE_CLOCK,
                [':namespace' => $this->namespace, ':key' => $this->mapData($item->getKey()), ':owner' => $reservation['owner'],
                    ':payload' => $payload, ':expiry' => $expiry],
            );
        });
    }

    /**
     * @internal
     * @phpstan-param FencedReservation $reservation
     * @psalm-param FencedReservation $reservation
     * @throws NodeCacheStorageException
     */
    public function releaseFenced(string $key, array $reservation): void
    {
        try {
            $this->assertWritableTransaction();
            $this->fencedStatement(
                'DELETE FROM ' . self::TABLE . ' WHERE namespace = :namespace AND cache_key = :key AND payload = CAST(:owner AS BLOB)',
                [':namespace' => $this->namespace, ':key' => $this->mapData($key), ':owner' => $reservation['owner']],
            );
        } finally {
            --$this->activeFences;
        }
    }

    /**
     * @internal
     * @param list<string> $tags
     * @phpstan-return FencedReservation
     * @psalm-return FencedReservation
     * @throws CacheBackendException
     * @throws NodeCacheStorageException
     * @throws \Random\RandomException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    public function reserveFenced(string $key, array $tags): array
    {
        $this->assertWritableTransaction();
        $mapped = $this->mapData($key);
        $previous = AdapterValueNormalizer::nullableString($this->fencedStatement(
            'SELECT payload FROM ' . self::TABLE . ' WHERE namespace = :namespace AND cache_key = :key '
            . 'AND (expires_at IS NULL OR expires_at > ' . self::FENCE_CLOCK . ')',
            [':namespace' => $this->namespace, ':key' => $mapped],
        )->fetchColumn());
        if ($previous !== null) {
            if (str_starts_with($previous, self::FENCE_PREFIX)) {
                throw new CacheBackendException('A node cache resolver cannot reserve publication for this key.');
            }
            $record = $this->decodeStateRecord($previous, $key);
            if ($record !== null && $this->atomicTagsCurrent($record->tags)) {
                throw new CacheBackendException('A node cache resolver cannot reserve publication for this key.');
            }
        }
        $generations = $tags === [] ? [] : $this->getTagGenerations($tags);
        $this->assertWritableTransaction();
        if ($this->activeFences >= 128) {
            throw new CacheBackendException('The node cache reached its active resolver limit.');
        }
        $owner = self::FENCE_PREFIX . self::newGeneration();
        $deadline = microtime(true) + $this->options()->rememberLockLeaseSeconds;
        $changed = $this->fencedStatement(
            'INSERT INTO ' . self::TABLE . ' (namespace, cache_key, payload, expires_at) '
            . 'VALUES (:namespace, :key, CAST(:owner AS BLOB), :deadline) '
            . 'ON CONFLICT(namespace, cache_key) DO UPDATE SET payload = excluded.payload, expires_at = excluded.expires_at '
            . 'WHERE expires_at <= ' . self::FENCE_CLOCK . ' OR CAST(payload AS BLOB) = CAST(:previous AS BLOB)',
            [':namespace' => $this->namespace, ':key' => $mapped, ':owner' => $owner, ':deadline' => $deadline, ':previous' => $previous],
        )->rowCount();
        if ($changed !== 1) {
            throw new CacheBackendException('A node cache resolver cannot reserve publication for this key.');
        }
        ++$this->activeFences;

        return ['owner' => $owner, 'deadline' => $deadline, 'tags' => $generations];
    }

    /**
     * @param array<int|string, string> $tags
     */
    private function atomicTagsCurrent(array $tags): bool
    {
        if ($tags === []) {
            return true;
        }
        $actual = $this->readTagGenerations(array_map(static fn(int|string $tag): string => (string) $tag, array_keys($tags)));

        return array_all($tags, static fn(string $generation, int|string $tag): bool => ($actual[$tag] ?? null) === $generation);
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws Throwable
     */
    private function atomicTransaction(callable $operation): mixed
    {
        if ($this->ownsTransaction || $this->connection->inTransaction()) {
            throw new NodeCacheStorageException('Node atomic operations require an owned transaction.');
        }
        if ($this->connection->exec('BEGIN IMMEDIATE') === false) {
            throw new NodeCacheStorageException('Unable to begin node atomic transaction.');
        }
        $this->ownsTransaction = true;

        try {
            $result = $operation();
            if ($this->connection->exec('COMMIT') === false) {
                throw new NodeCacheStorageException('Unable to commit node atomic transaction.');
            }

            return $result;
        } catch (Throwable $failure) {
            try {
                $this->connection->exec('ROLLBACK');
            } catch (Throwable) {
                // Keep the original failure.
            }

            throw $failure;
        } finally {
            $this->ownsTransaction = false;
        }
    }

    /**
     * @param array<string, float|int|string|null> $bindings
     * @psalm-return PDOStatement<*>
     * @throws NodeCacheStorageException
     */
    private function fencedStatement(string $sql, array $bindings): PDOStatement
    {
        try {
            $statement = $this->connection->prepare($sql);
            if ($statement === false || !$statement->execute($bindings)) {
                throw new NodeCacheStorageException('Unable to execute a node cache resolver statement.');
            }

            return $statement;
        } catch (PDOException $failure) {
            throw $this->storageException('Unable to execute a node cache resolver statement.', $failure);
        }
    }
}
