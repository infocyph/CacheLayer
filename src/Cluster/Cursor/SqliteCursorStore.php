<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cluster\Cursor;

use Infocyph\CacheLayer\Cluster\ClusterInput;
use Infocyph\CacheLayer\Cluster\Exception\ClusterCacheException;
use Infocyph\CacheLayer\Node\Connection\NodeSqliteConnection;
use Infocyph\CacheLayer\Node\NodeCacheConfig;
use PDO;
use PDOException;
use PDOStatement;

final readonly class SqliteCursorStore implements CursorStoreInterface
{
    private const string SCOPE = 'cluster_name = :cluster AND node_id = :node_id '
        . 'AND namespace_name = :namespace AND transport_identity = :transport_identity';

    private const string TABLE = 'cachelayer_cluster_cursors_v3';

    private string $cluster;

    private PDO $connection;

    private string $namespace;

    private string $nodeId;

    private string $transportIdentity;

    /**
     * @throws \Infocyph\CacheLayer\Cluster\Exception\ClusterConfigurationException
     * @throws ClusterCacheException
     */
    public function __construct(
        string $sqliteFile,
        string $cluster,
        string $nodeId,
        string $namespace,
        string $transportIdentity,
        ?PDO $connection = null,
    ) {
        $this->cluster = ClusterInput::cluster($cluster);
        $this->nodeId = ClusterInput::nodeId($nodeId);
        $this->namespace = ClusterInput::namespace($namespace);
        $this->transportIdentity = ClusterInput::transportIdentity($transportIdentity);
        $this->connection = $connection ?? NodeSqliteConnection::create(
            new NodeCacheConfig($sqliteFile, 'cluster-cursor'),
        );
        $this->createSchemaIfMissing();
    }

    /**
     * @throws ClusterCacheException
     */
    #[\Override]
    public function advance(string $eventId): void
    {
        if ($eventId === '') {
            throw new ClusterCacheException('Cluster cursor event IDs cannot be empty.');
        }

        $this->write($eventId);
    }

    /**
     * @throws ClusterCacheException
     */
    #[\Override]
    public function current(): ?string
    {
        $cursor = $this->query(
            'SELECT last_event_id FROM ' . self::TABLE . ' WHERE ' . self::SCOPE,
            'Unable to read the cluster cursor.',
        )->fetchColumn();

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }

    /**
     * @internal
     * @throws ClusterCacheException
     */
    public function initializeIfMissing(): bool
    {
        return $this->write(null, initializeOnly: true);
    }

    /**
     * @internal
     * @throws ClusterCacheException
     */
    public function replaceIfCurrent(?string $expected, ?string $eventId): void
    {
        $updated = $this->query(
            'UPDATE ' . self::TABLE . ' SET last_event_id = :event_id, updated_at = :updated_at '
            . 'WHERE ' . self::SCOPE . ' AND last_event_id IS :expected',
            'Unable to update the cluster cursor.',
            [':event_id' => $eventId, ':updated_at' => time(), ':expected' => $expected],
        )->rowCount();

        if ($updated !== 1 && ($expected !== null || !$this->write($eventId, initializeOnly: true))) {
            throw new ClusterCacheException('The cluster cursor changed during invalidation. Retry from its current position.');
        }
    }

    /**
     * @throws ClusterCacheException
     */
    #[\Override]
    public function requiresRecovery(): bool
    {
        return $this->query(
            'SELECT 1 FROM ' . self::TABLE . ' WHERE ' . self::SCOPE,
            'Unable to inspect the scoped cluster cursor.',
        )->fetchColumn() === false;
    }

    /**
     * @throws ClusterCacheException
     */
    #[\Override]
    public function reset(?string $eventId): void
    {
        $this->write($eventId);
    }

    /**
     * @throws ClusterCacheException
     */
    #[\Override]
    public function updatedAt(): ?int
    {
        $updatedAt = $this->query(
            'SELECT updated_at FROM ' . self::TABLE . ' WHERE ' . self::SCOPE,
            'Unable to read the cluster cursor update time.',
        )->fetchColumn();

        return is_int($updatedAt) || (is_string($updatedAt) && ctype_digit($updatedAt))
            ? (int) $updatedAt
            : null;
    }

    /**
     * @throws ClusterCacheException
     */
    private function createSchemaIfMissing(): void
    {
        try {
            $this->connection->exec(
                'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' ('
                . 'cluster_name TEXT NOT NULL, node_id TEXT NOT NULL, namespace_name TEXT NOT NULL, '
                . 'transport_identity TEXT NOT NULL, last_event_id TEXT, updated_at INTEGER NOT NULL, '
                . 'PRIMARY KEY (cluster_name, node_id, namespace_name, transport_identity)) WITHOUT ROWID',
            );
        } catch (PDOException $exception) {
            throw new ClusterCacheException('Unable to initialize the cluster cursor store.', 0, $exception);
        }
    }

    /**
     * @param array<string, int|string|null> $values
     * @psalm-return PDOStatement<mixed>
     * @throws ClusterCacheException
     */
    private function query(string $sql, string $failureMessage, array $values = []): PDOStatement
    {
        try {
            $statement = $this->connection->prepare($sql);
            if ($statement === false || !$statement->execute($this->scopeParameters() + $values)) {
                throw new ClusterCacheException($failureMessage);
            }

            return $statement;
        } catch (PDOException $exception) {
            throw new ClusterCacheException($failureMessage, 0, $exception);
        }
    }

    /** @return array<string, string> */
    private function scopeParameters(): array
    {
        return [
            ':cluster' => $this->cluster,
            ':node_id' => $this->nodeId,
            ':namespace' => $this->namespace,
            ':transport_identity' => $this->transportIdentity,
        ];
    }

    /**
     * @throws ClusterCacheException
     */
    private function write(?string $eventId, bool $initializeOnly = false): bool
    {
        $conflict = $initializeOnly ? 'DO NOTHING'
            : 'DO UPDATE SET last_event_id = excluded.last_event_id, updated_at = excluded.updated_at';

        return $this->query(
            'INSERT INTO ' . self::TABLE . ' '
            . '(cluster_name, node_id, namespace_name, transport_identity, last_event_id, updated_at) '
            . 'VALUES (:cluster, :node_id, :namespace, :transport_identity, :event_id, :updated_at) '
            . 'ON CONFLICT(cluster_name, node_id, namespace_name, transport_identity) ' . $conflict,
            'Unable to update the cluster cursor.',
            [':event_id' => $eventId, ':updated_at' => time()],
        )->rowCount() === 1;
    }
}
