<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cluster\Transport\Pdo;

use Infocyph\CacheLayer\Cluster\Event\InvalidationBatch;
use Infocyph\CacheLayer\Cluster\Event\InvalidationEvent;
use Infocyph\CacheLayer\Cluster\Event\InvalidationEventType;
use Infocyph\CacheLayer\Cluster\Exception\ClusterTransportException;
use Infocyph\CacheLayer\Cluster\Transport\InvalidationTransportData;
use Infocyph\CacheLayer\Cluster\Transport\InvalidationTransportInspectorInterface;
use Infocyph\CacheLayer\Cluster\Transport\TransactionalInvalidationTransportInterface;
use PDO;
use PDOException;
use Throwable;

final readonly class PdoInvalidationTransport implements InvalidationTransportInspectorInterface, TransactionalInvalidationTransportInterface
{
    private string $driver;

    /**
     * @throws ClusterTransportException
     */
    public function __construct(
        private PDO $connection,
        bool $allowSqliteForTesting = false,
        bool $initializeSchema = true,
    ) {
        $this->connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->driver = PdoInvalidationSchema::validateConnection($connection, $allowSqliteForTesting);
        if ($initializeSchema) {
            PdoInvalidationSchema::install($connection, $allowSqliteForTesting);
        }
    }

    /**
     * @throws \Infocyph\CacheLayer\Cluster\Exception\ClusterCacheException
     * @throws ClusterTransportException
     */
    #[\Override]
    public function consumeAfter(string $cluster, ?string $cursor, int $limit): InvalidationBatch
    {
        if ($limit < 1) {
            return new InvalidationBatch([]);
        }

        try {
            $statement = $this->connection->prepare($this->consumeSql($cursor));
            $statement->bindValue(':cluster', $cluster, PDO::PARAM_STR);
            if ($cursor !== null) {
                $statement->bindValue(':cursor', $this->eventId($cursor), PDO::PARAM_STR);
            }
            $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
            $statement->execute();
        } catch (PDOException $exception) {
            throw new ClusterTransportException('Unable to consume invalidation events.', 0, $exception);
        }

        $events = [];
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $events[] = $this->eventFromRow(InvalidationTransportData::stringKeys($row));
        }

        return new InvalidationBatch($events);
    }

    /**
     * @throws ClusterTransportException
     */
    #[\Override]
    public function countAfter(string $cluster, ?string $cursor): int
    {
        try {
            $sql = 'SELECT COUNT(*) FROM ' . PdoInvalidationSchema::EVENT_TABLE
                . ' WHERE cluster_name = :cluster';
            if ($cursor !== null) {
                $sql .= ' AND event_id > :cursor';
            }
            $statement = $this->connection->prepare($sql);
            $statement->bindValue(':cluster', $cluster, PDO::PARAM_STR);
            if ($cursor !== null) {
                $statement->bindValue(':cursor', $this->eventId($cursor), PDO::PARAM_STR);
            }
            $statement->execute();
            $count = $statement->fetchColumn();
        } catch (PDOException $exception) {
            throw new ClusterTransportException('Unable to count pending invalidation events.', 0, $exception);
        }

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @throws ClusterTransportException
     */
    #[\Override]
    public function isCursorBefore(string $cursor, string $oldestAvailableId): bool
    {
        $cursor = $this->eventId($cursor);
        $oldestAvailableId = $this->eventId($oldestAvailableId);

        return strlen($cursor) === strlen($oldestAvailableId)
            ? strcmp($cursor, $oldestAvailableId) < 0
            : strlen($cursor) < strlen($oldestAvailableId);
    }

    /**
     * @throws ClusterTransportException
     */
    #[\Override]
    public function newestAvailableId(string $cluster): ?string
    {
        return $this->eventBoundary($cluster, 'MAX');
    }

    /**
     * @throws ClusterTransportException
     */
    #[\Override]
    public function oldestAvailableId(string $cluster): ?string
    {
        try {
            $statement = $this->connection->prepare(
                'SELECT MIN(event_id) FROM ' . PdoInvalidationSchema::EVENT_TABLE
                . ' WHERE cluster_name = :cluster',
            );
            $statement->execute([':cluster' => $cluster]);
            $id = $statement->fetchColumn();
        } catch (PDOException $exception) {
            throw new ClusterTransportException('Unable to read the oldest invalidation event ID.', 0, $exception);
        }

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (string) $id : null;
    }

    /**
     * @throws ClusterTransportException
     */
    public function pruneBefore(int $retentionBoundary, int $limit = 5_000): int
    {
        if ($limit < 1) {
            return 0;
        }

        try {
            $statement = $this->connection->prepare($this->pruneSql());
            $statement->bindValue(':boundary', $retentionBoundary, PDO::PARAM_INT);
            $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
            $statement->execute();
        } catch (PDOException $exception) {
            throw new ClusterTransportException('Unable to prune invalidation events.', 0, $exception);
        }

        return $statement->rowCount();
    }

    /**
     * @throws ClusterTransportException
     */
    #[\Override]
    public function publish(InvalidationEvent $event): string
    {
        $ownsTransaction = !$this->connection->inTransaction();
        $transactionStarted = false;

        try {
            if ($ownsTransaction) {
                $this->connection->beginTransaction();
                $transactionStarted = true;
            }

            $id = $this->publishLocked($this->connection, $event);

            if ($ownsTransaction) {
                $this->connection->commit();
                $transactionStarted = false;
            }

            return $id;
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                try {
                    $this->connection->rollBack();
                } catch (Throwable) {
                    // Preserve the original publication failure; never replay an unknown outcome.
                }
            }
            if ($exception instanceof ClusterTransportException) {
                throw $exception;
            }

            throw new ClusterTransportException('Unable to publish an invalidation event.', 0, $exception);
        }
    }

    /**
     * @throws ClusterTransportException
     */
    #[\Override]
    public function publishWithinTransaction(PDO $connection, InvalidationEvent $event): string
    {
        if ($connection !== $this->connection || !$connection->inTransaction()) {
            throw new ClusterTransportException(
                'Transactional outbox publishing requires this transport connection and an active transaction.',
            );
        }

        return $this->publishLocked($connection, $event);
    }

    private function consumeSql(?string $cursor): string
    {
        $where = 'cluster_name = :cluster';
        if ($cursor !== null) {
            $where .= ' AND event_id > :cursor';
        }

        return 'SELECT event_id, cluster_name, namespace_name, event_type, identifier, origin_node_id, created_at '
            . 'FROM ' . PdoInvalidationSchema::EVENT_TABLE . ' WHERE ' . $where
            . ' ORDER BY event_id ASC LIMIT :limit';
    }

    /**
     * @throws ClusterTransportException
     */
    private function eventBoundary(string $cluster, string $aggregate): ?string
    {
        try {
            $statement = $this->connection->prepare(
                'SELECT ' . $aggregate . '(event_id) FROM ' . PdoInvalidationSchema::EVENT_TABLE
                . ' WHERE cluster_name = :cluster',
            );
            $statement->execute([':cluster' => $cluster]);
            $id = $statement->fetchColumn();
        } catch (PDOException $exception) {
            throw new ClusterTransportException('Unable to read invalidation event boundary.', 0, $exception);
        }

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (string) $id : null;
    }

    /**
     * @param array $row The row argument.
     * @phpstan-param array<string, mixed> $row
     * @throws ClusterTransportException
     * @throws \Infocyph\CacheLayer\Cluster\Exception\ClusterCacheException
     */
    private function eventFromRow(array $row): InvalidationEvent
    {
        $type = InvalidationEventType::tryFrom(
            InvalidationTransportData::requiredString($row, 'event_type', 'PDO transport'),
        );
        if ($type === null) {
            throw new ClusterTransportException('Invalid invalidation event record returned by PDO transport.');
        }

        $identifier = $row['identifier'] ?? null;
        if ($identifier !== null && !is_string($identifier)) {
            throw new ClusterTransportException('Invalid invalidation event identifier returned by PDO transport.');
        }

        return new InvalidationEvent(
            $this->eventIdFromValue($row['event_id'] ?? null),
            InvalidationTransportData::requiredString($row, 'cluster_name', 'PDO transport'),
            InvalidationTransportData::requiredString($row, 'namespace_name', 'PDO transport'),
            $type,
            $identifier,
            InvalidationTransportData::requiredString($row, 'origin_node_id', 'PDO transport'),
            InvalidationTransportData::unsignedInteger(
                $row['created_at'] ?? null,
                'invalidation event timestamp',
                'PDO transport',
            ),
        );
    }

    /**
     * @throws ClusterTransportException
     */
    private function eventId(string $id): string
    {
        if (!ctype_digit($id)) {
            throw new ClusterTransportException('PDO invalidation transport requires unsigned numeric event IDs.');
        }

        $normalized = ltrim($id, '0');

        return $normalized === '' ? '0' : $normalized;
    }

    /**
     * @throws ClusterTransportException
     */
    private function eventIdFromValue(mixed $value): string
    {
        if (is_int($value) && $value >= 0) {
            return (string) $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return $value;
        }

        throw new ClusterTransportException('Invalid invalidation event ID returned by PDO transport.');
    }

    /**
     * @throws ClusterTransportException
     */
    private function insert(PDO $connection, InvalidationEvent $event): string
    {
        try {
            $statement = $connection->prepare(
                'INSERT INTO ' . PdoInvalidationSchema::EVENT_TABLE . ' '
                . '(cluster_name, namespace_name, event_type, identifier, origin_node_id, created_at) '
                . 'VALUES (:cluster, :namespace, :type, :identifier, :origin, :created_at)',
            );
            $statement->execute([
                ':cluster' => $event->cluster,
                ':namespace' => $event->namespace,
                ':type' => $event->type->value,
                ':identifier' => $event->identifier,
                ':origin' => $event->originNodeId,
                ':created_at' => $event->createdAt,
            ]);
            $id = $connection->lastInsertId();
        } catch (PDOException $exception) {
            throw new ClusterTransportException('Unable to publish an invalidation event.', 0, $exception);
        }

        $id = $this->eventIdFromValue($id);
        if ($this->eventId($id) === '0') {
            throw new ClusterTransportException('PDO invalidation transport did not return a positive event ID.');
        }

        return $id;
    }

    /**
     * @throws ClusterTransportException
     */
    private function lockCluster(PDO $connection, string $cluster): void
    {
        try {
            $statement = $connection->prepare($this->lockRowInsertSql());
            $statement->execute([':cluster' => $cluster]);
            if ($this->driver === 'sqlite') {
                return;
            }

            $statement = $connection->prepare(
                'SELECT cluster_name FROM ' . PdoInvalidationSchema::LOCK_TABLE
                . ' WHERE cluster_name = :cluster FOR UPDATE',
            );
            $statement->execute([':cluster' => $cluster]);
            if ($statement->fetchColumn() === false) {
                throw new ClusterTransportException('Unable to acquire the invalidation publication lock.');
            }
        } catch (PDOException $exception) {
            throw new ClusterTransportException('Unable to acquire the invalidation publication lock.', 0, $exception);
        }
    }

    private function lockRowInsertSql(): string
    {
        return match ($this->driver) {
            'mysql' => 'INSERT INTO ' . PdoInvalidationSchema::LOCK_TABLE
                . ' (cluster_name) VALUES (:cluster) '
                . 'ON DUPLICATE KEY UPDATE cluster_name = VALUES(cluster_name)',
            'pgsql' => 'INSERT INTO ' . PdoInvalidationSchema::LOCK_TABLE
                . ' (cluster_name) VALUES (:cluster) ON CONFLICT (cluster_name) DO NOTHING',
            default => 'INSERT OR IGNORE INTO ' . PdoInvalidationSchema::LOCK_TABLE
                . ' (cluster_name) VALUES (:cluster)',
        };
    }

    private function pruneSql(): string
    {
        $selection = 'SELECT event_id FROM ' . PdoInvalidationSchema::EVENT_TABLE
            . ' WHERE created_at < :boundary ORDER BY event_id LIMIT :limit';
        if ($this->driver === 'mysql') {
            $selection = 'SELECT event_id FROM (' . $selection . ') AS cachelayer_prunable_events';
        }

        return 'DELETE FROM ' . PdoInvalidationSchema::EVENT_TABLE . ' WHERE event_id IN (' . $selection . ')';
    }

    /**
     * @throws ClusterTransportException
     */
    private function publishLocked(PDO $connection, InvalidationEvent $event): string
    {
        $this->lockCluster($connection, $event->cluster);

        return $this->insert($connection, $event);
    }
}
