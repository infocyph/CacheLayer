<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheRecord;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use PDO;
use PDOException;
use Psr\Cache\CacheItemInterface;
use RuntimeException;
use Throwable;

/** @internal PDO atomic protocol kept separate from normal cache mechanics. */
trait PdoAtomicOperations
{
    /**
     * @throws RuntimeException
     * @throws Throwable
     */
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

        return $this->atomicTransaction(function () use ($key, $expected, $replacement, $expiration): bool {
            $row = $this->atomicFetchRow($key);
            $record = $row === null ? null : $this->recordFromRow($key, $row);
            if (!$record instanceof CacheRecord
                || !$this->atomicRecordTagsAreCurrent($record)
                || $record->value !== $expected) {
                return false;
            }

            $payload = $this->encodeItem($replacement, $expiration['expiresAt']);

            return !CachePayloadCodec::isExpired($expiration['expiresAt'])
                && $this->atomicObservationStillMatches($key, $row, $record)
                && $this->atomicUpdateExisting($key, $payload, $expiration['expiresAt']);
        });
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws RuntimeException
     * @throws Throwable
     */
    public function atomicGetAndDelete(string $key): CacheItemInterface
    {
        $this->discardDeferredKey($key);

        if (!$this->supportsAtomicCache()) {
            return $this->genericMiss($key);
        }

        return $this->atomicTransaction(function () use ($key): CacheItemInterface {
            $row = $this->atomicFetchRow($key);
            if ($row === null) {
                return $this->genericMiss($key);
            }

            $record = $this->recordFromRow($key, $row);
            if (!$this->atomicObservationStillMatches($key, $row)) {
                return $this->genericMiss($key);
            }
            if (!$this->deleteItem($key)) {
                throw new RuntimeException('Atomic PDO cache deletion failed.');
            }
            if (!$record instanceof CacheRecord || !$this->atomicRecordTagsAreCurrent($record)) {
                return $this->genericMiss($key);
            }

            return $this->genericItemFromRecord($key, $record);
        });
    }

    /**
     * @throws RuntimeException
     * @throws Throwable
     */
    public function atomicSetIfAbsent(CacheItemInterface $item): bool
    {
        if (!$this->supportsAtomicCache() || !$this->supportsItem($item)) {
            return false;
        }
        $expiration = CachePayloadCodec::expirationFromItem($item);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return false;
        }

        return $this->atomicTransaction(function () use ($item, $expiration): bool {
            $key = $item->getKey();
            $row = $this->atomicFetchRow($key);
            $record = $row === null ? null : $this->recordFromRow($key, $row);
            if ($record instanceof CacheRecord && $this->atomicRecordTagsAreCurrent($record)) {
                return false;
            }

            $payload = $this->encodeItem($item, $expiration['expiresAt']);

            return !CachePayloadCodec::isExpired($expiration['expiresAt'])
                && $this->atomicObservationStillMatches($key, $row)
                && ($row === null
                    ? $this->atomicInsertIfMissing($key, $payload, $expiration['expiresAt'])
                    : $this->atomicUpdateExisting($key, $payload, $expiration['expiresAt']));
        });
    }

    public function supportsAtomicCache(): bool
    {
        return in_array($this->driver, ['sqlite', 'pgsql', 'mysql', 'mariadb'], true);
    }

    /**
     * @return array{payload:string, expires:int|null}|null
     * @throws CacheBackendException
     */
    private function atomicFetchRow(string $key): ?array
    {
        $suffix = in_array($this->driver, ['pgsql', 'mysql', 'mariadb'], true) ? ' FOR UPDATE' : '';
        $statement = $this->pdo->prepare(
            "SELECT payload, expires FROM {$this->table} "
            . "WHERE namespace = ? AND kind = ? AND cache_key = ?{$suffix}",
        );
        $statement->execute([$this->namespace, self::KIND_DATA, $key]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $payload = $this->readPayload($row['payload'] ?? null, $this->options()->maxPayloadBytes);
        if ($payload === null) {
            return null;
        }

        return [
            'payload' => $payload,
            'expires' => is_numeric($row['expires'] ?? null) ? (int) $row['expires'] : null,
        ];
    }

    /**
     * @throws PDOException
     */
    private function atomicInsertIfMissing(string $key, string $payload, ?int $expires): bool
    {
        if (in_array($this->driver, ['pgsql', 'sqlite'], true)) {
            $sql = "INSERT INTO {$this->table} (namespace, kind, cache_key, payload, expires) "
                . 'VALUES (?, ?, ?, ?, ?) ON CONFLICT (namespace, kind, cache_key) DO NOTHING';
        } else {
            $sql = "INSERT INTO {$this->table} "
                . '(namespace, kind, cache_key, payload, expires) VALUES (?, ?, ?, ?, ?)';
        }
        $statement = $this->pdo->prepare($sql);
        if ($this->driver === 'pgsql') {
            $statement->bindValue(1, $this->namespace, PDO::PARAM_STR);
            $statement->bindValue(2, self::KIND_DATA, PDO::PARAM_STR);
            $statement->bindValue(3, $key, PDO::PARAM_STR);
            $statement->bindValue(4, $payload, PDO::PARAM_LOB);
            $this->bindExpiration($statement, 5, $expires);
            $statement->execute();
        } else {
            try {
                $statement->execute([$this->namespace, self::KIND_DATA, $key, $payload, $expires]);
            } catch (PDOException $failure) {
                if (in_array($this->driver, ['mysql', 'mariadb'], true)
                    && ($failure->errorInfo[0] ?? null) === '23000'
                    && in_array($failure->errorInfo[1] ?? null, [1062, '1062'], true)
                    && $this->atomicFetchRow($key) !== null) {
                    return false;
                }

                throw $failure;
            }
        }

        return $statement->rowCount() === 1;
    }

    /**
     * @param array{payload:string, expires:int|null}|null $observed
     * @throws CacheBackendException
     */
    private function atomicObservationStillMatches(string $key, ?array $observed, ?CacheRecord $liveRecord = null): bool
    {
        $options = $this->options();
        if (!$options->allowObjects && !$options->allowClosures) {
            return true;
        }

        // A serialization callback may write through the PDO connection holding this transaction.
        $current = $this->atomicFetchRow($key);
        if ($current === null || $observed === null) {
            return $current === $observed;
        }

        return $current['expires'] === $observed['expires'] && hash_equals($observed['payload'], $current['payload'])
            && ($liveRecord === null || (!CachePayloadCodec::isExpired($current['expires'])
                && !CachePayloadCodec::isExpired($liveRecord->expiresAt) && $this->atomicRecordTagsAreCurrent($liveRecord)));
    }

    /** @throws CacheBackendException */
    private function atomicRecordTagsAreCurrent(CacheRecord $record): bool
    {
        if ($record->tags === []) {
            return true;
        }

        $rows = $this->fetchRows(self::KIND_TAG, array_map(static fn(int|string $tag): string => (string) $tag, array_keys($record->tags)));
        foreach ($record->tags as $tag => $generation) {
            $tag = (string) $tag;
            if (($rows[$tag]['payload'] ?? null) !== $generation) {
                return false;
            }
        }

        return true;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     * @throws RuntimeException
     * @throws Throwable
     */
    private function atomicTransaction(callable $callback): mixed
    {
        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('Atomic PDO cache operations require ownership of the PDO transaction.');
        }

        $sqlite = $this->driver === 'sqlite';
        $deadline = hrtime(true) + 5_000_000_000;
        for ($attempt = 0; ; ++$attempt) {
            $started = false;

            try {
                $this->beginAtomicTransaction($sqlite);
                $started = true;
                $result = $callback();
                $this->commitAtomicTransaction($sqlite);

                return $result;
            } catch (Throwable $failure) {
                if ($started && !$this->rollbackAtomicTransaction($sqlite)) {
                    throw $failure;
                }
                if (!$this->canRetryAtomicFailure($failure, $started || $sqlite, $attempt, $deadline)) {
                    throw $failure;
                }

                // Re-read authoritative state only after a definitive abort.
                usleep(mt_rand(500, 1_000) * ($attempt + 1));
            }
        }
    }

    private function atomicUpdateExisting(string $key, string $payload, ?int $expires): bool
    {
        $statement = $this->pdo->prepare(
            "UPDATE {$this->table} SET payload = ?, expires = ? "
            . 'WHERE namespace = ? AND kind = ? AND cache_key = ?',
        );

        if ($this->driver !== 'pgsql') {
            return $statement->execute([$payload, $expires, $this->namespace, self::KIND_DATA, $key]);
        }

        $statement->bindValue(1, $payload, PDO::PARAM_LOB);
        $this->bindExpiration($statement, 2, $expires);
        $statement->bindValue(3, $this->namespace, PDO::PARAM_STR);
        $statement->bindValue(4, self::KIND_DATA, PDO::PARAM_STR);
        $statement->bindValue(5, $key, PDO::PARAM_STR);

        return $statement->execute();
    }

    /** @throws RuntimeException */
    private function beginAtomicTransaction(bool $sqlite): void
    {
        if (!($sqlite ? $this->pdo->exec('BEGIN IMMEDIATE') !== false : $this->pdo->beginTransaction())) {
            throw new RuntimeException('Unable to begin atomic PDO cache transaction.');
        }
    }

    private function canRetryAtomicFailure(Throwable $failure, bool $retryablePhase, int $attempt, int $deadline): bool
    {
        $options = $this->options();

        return $retryablePhase && $attempt < 7 && hrtime(true) < $deadline
            && !$options->allowObjects && !$options->allowClosures && $this->isRetryableAtomicFailure($failure);
    }

    /** @throws RuntimeException */
    private function commitAtomicTransaction(bool $sqlite): void
    {
        if (!($sqlite ? $this->pdo->exec('COMMIT') !== false : $this->pdo->commit())) {
            throw new RuntimeException('Unable to commit atomic PDO cache transaction.');
        }
    }

    private function isRetryableAtomicFailure(Throwable $failure): bool
    {
        if (!$failure instanceof PDOException) {
            return false;
        }

        return match ($this->driver) {
            'pgsql' => in_array($failure->errorInfo[0] ?? null, ['40001', '40P01'], true),
            'mysql', 'mariadb' => (($failure->errorInfo[0] ?? null) === '40001'
                && in_array($failure->errorInfo[1] ?? null, [1213, '1213'], true))
                || (($failure->errorInfo[0] ?? null) === 'HY000'
                    && in_array($failure->errorInfo[1] ?? null, [1205, '1205'], true)),
            'sqlite' => in_array($failure->errorInfo[1] ?? null, [5, '5', 261, '261', 517, '517', 773, '773'], true),
            default => false,
        };
    }

    /**
     * @param array{payload:string, expires:int|null} $row
     * @throws CacheBackendException
     */
    private function recordFromRow(string $key, array $row): ?CacheRecord
    {
        if (CachePayloadCodec::isExpired($row['expires'])) {
            return null;
        }

        return $this->decodeStateRecord($row['payload'], $key);
    }

    private function rollbackAtomicTransaction(bool $sqlite): bool
    {
        try {
            if ($sqlite) {
                return $this->pdo->exec('ROLLBACK') !== false;
            }

            return !$this->pdo->inTransaction() || $this->pdo->rollBack();
        } catch (Throwable) {
            return false;
        }
    }
}
