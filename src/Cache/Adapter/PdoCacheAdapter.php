<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Infocyph\CacheLayer\Support\FilesystemTrust;
use PDO;
use PDOException;
use PDOStatement;
use Psr\Cache\CacheItemInterface;
use RuntimeException;

final class PdoCacheAdapter extends AbstractCacheAdapter implements ConditionalAtomicCachePoolInterface
{
    use PdoAtomicOperations;

    private const int BATCH_SIZE = 250;

    private const string DEFAULT_SQLITE_DIR = 'cachelayer/pdo';

    private const string KIND_DATA = 'data';

    private const string KIND_TAG = 'tag';

    private readonly string $driver;

    private readonly string $namespace;

    private readonly PDO $pdo;

    private readonly string $table;

    /**
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    public function __construct(
        string $namespace = 'default',
        #[\SensitiveParameter]
        ?string $dsn = null,
        ?string $username = null,
        #[\SensitiveParameter]
        ?string $password = null,
        ?PDO $pdo = null,
        string $table = 'cachelayer_entries',
        bool $initializeSchema = true,
    ) {
        if (preg_match('/^[A-Za-z0-9_]+$/D', $table) !== 1) {
            throw new RuntimeException('Invalid PDO cache table name.');
        }

        $this->namespace = CacheInput::namespace($namespace);
        $this->table = $table;
        $resolvedDsn = $dsn ?? 'sqlite:' . self::defaultSqliteFileForNamespace($this->namespace);
        self::assertSqliteTarget($resolvedDsn);
        if ($pdo instanceof PDO) {
            $this->pdo = $pdo;
        } else {
            try {
                $this->pdo = new PDO($resolvedDsn, $username, $password);
            } catch (PDOException) {
                throw new RuntimeException('Unable to connect to the PDO cache backend.');
            }
        }
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->driver = AdapterValueNormalizer::pdoDriver($this->pdo);
        if ($this->driver === 'sqlite') {
            $this->configureSqlite();
        }
        if ($initializeSchema) {
            PdoCacheSchema::install($this->pdo, $this->table);
        }
    }

    /**
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    public static function defaultSqliteFileForNamespace(string $namespace): string
    {
        $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, self::DEFAULT_SQLITE_DIR);
        if (FilesystemTrust::containsSymlink($directory)) {
            throw new RuntimeException("Refusing symlinked SQLite cache directory: {$directory}");
        }
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException("Unable to create SQLite cache directory: {$directory}");
        }
        $permissions = fileperms($directory);
        if (!is_writable($directory) || ($permissions !== false && (($permissions & 0x0002) === 0x0002))) {
            throw new RuntimeException("SQLite cache directory must be writable and not world-writable: {$directory}");
        }

        return $directory . DIRECTORY_SEPARATOR . 'cache_' . CacheInput::namespace($namespace) . '.sqlite';
    }

    #[\Override]
    public function clear(): bool
    {
        $statement = $this->pdo->prepare("DELETE FROM {$this->table} WHERE namespace = ?");
        $cleared = $statement->execute([$this->namespace]);
        $this->clearDeferred();

        return $cleared;
    }

    #[\Override]
    public function deleteItem(string $key): bool
    {
        $this->discardDeferredKey($key);

        $statement = $this->pdo->prepare(
            "DELETE FROM {$this->table} WHERE namespace = ? AND kind = ? AND cache_key = ?",
        );

        return $statement->execute([$this->namespace, self::KIND_DATA, $key]);
    }

    /** @param array<array-key, string> $keys */
    #[\Override]
    public function deleteItems(array $keys): bool
    {
        $this->discardDeferredKeys($keys);
        $keys = array_values($keys);

        return $this->deleteByKind(self::KIND_DATA, $keys);
    }

    public function getClient(): PDO
    {
        return $this->pdo;
    }

    /**
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function getItem(string $key): CacheItem
    {
        $rows = $this->fetchRows(self::KIND_DATA, [$key]);
        $row = $rows[$key] ?? null;
        if (!is_array($row)) {
            return $this->genericMiss($key);
        }

        $item = $this->hydrate($key, $row);

        return $item ?? $this->genericMiss($key);
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     * @throws RuntimeException
     */
    #[\Override]
    public function getTagGenerations(array $tags): array
    {
        return PdoTagGenerationStore::getOrInitialize(
            $this->pdo,
            $this->driver,
            $this->table,
            $this->namespace,
            $tags,
        );
    }

    /**
     * @throws CacheBackendException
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
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function multiFetch(array $keys): array
    {
        $rows = $this->fetchRows(self::KIND_DATA, $keys);
        $items = [];
        foreach ($keys as $key) {
            $row = $rows[$key] ?? null;
            $item = is_array($row) ? $this->hydrate($key, $row) : null;
            $items[$key] = $item ?? $this->genericMiss($key);
        }

        return $items;
    }

    /**
     * @throws RuntimeException
     */
    public function pruneExpired(int $limit = 1000): int
    {
        if ($limit < 1) {
            throw new RuntimeException('PDO prune limit must be positive.');
        }
        $statement = $this->pdo->prepare(
            "SELECT cache_key FROM {$this->table} WHERE namespace = ? AND kind = ? "
            . 'AND expires IS NOT NULL AND expires <= ? LIMIT ?',
        );
        $statement->bindValue(1, $this->namespace, PDO::PARAM_STR);
        $statement->bindValue(2, self::KIND_DATA, PDO::PARAM_STR);
        $cutoff = time();
        $statement->bindValue(3, $cutoff, PDO::PARAM_INT);
        $statement->bindValue(4, $limit, PDO::PARAM_INT);
        $statement->execute();
        $keys = $statement->fetchAll(PDO::FETCH_COLUMN);
        $keys = array_values(array_filter($keys, is_string(...)));

        return $this->deleteExpiredKeys($keys, $cutoff);
    }

    /** @param list<string> $tags */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        $rows = [];
        foreach ($tags as $tag) {
            $rows[] = [self::KIND_TAG, $tag, self::newGeneration(), null];
        }

        return $this->upsertRows($rows);
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        if (!$this->supportsItem($item)) {
            return false;
        }
        $expiration = CachePayloadCodec::expirationFromItem($item);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return $this->deleteItem($item->getKey());
        }

        return $this->upsertRows([[
            self::KIND_DATA,
            $item->getKey(),
            $this->encodeItem($item, $expiration['expiresAt']),
            $expiration['expiresAt'],
        ]]);
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function saveItems(array $items): bool
    {
        $rows = [];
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
            $rows[] = [
                self::KIND_DATA,
                $item->getKey(),
                $this->encodeItem($item, $expiration['expiresAt']),
                $expiration['expiresAt'],
            ];
        }

        return $this->deleteByKind(self::KIND_DATA, $expired) && $this->upsertRows($rows);
    }

    /**
     * @throws RuntimeException
     */
    private static function assertSqliteTarget(string $dsn): void
    {
        if (!str_starts_with($dsn, 'sqlite:')) {
            return;
        }

        $file = substr($dsn, strlen('sqlite:'));
        if ($file === '' || $file === ':memory:') {
            return;
        }
        if (FilesystemTrust::containsSymlink($file)) {
            throw new RuntimeException("Refusing symlinked SQLite cache path: {$file}");
        }
        if (file_exists($file) && !is_file($file)) {
            throw new RuntimeException("SQLite cache path is not a regular file: {$file}");
        }
    }

    /** @psalm-param PDOStatement<*> $statement */
    private function bindExpiration(PDOStatement $statement, int $position, ?int $expires): void
    {
        $statement->bindValue($position, $expires, $expires === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    }

    /** @throws PDOException */
    private function configureSqlite(): void
    {
        $this->pdo->exec('PRAGMA busy_timeout=5000');
        $deadline = hrtime(true) + 5_000_000_000;
        for ($attempt = 0; ; ++$attempt) {
            try {
                $this->pdo->exec('PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL;');

                return;
            } catch (PDOException $failure) {
                if ($attempt >= 7 || hrtime(true) >= $deadline || !$this->isRetryableAtomicFailure($failure)) {
                    throw $failure;
                }

                usleep(mt_rand(10_000, 20_000) * ($attempt + 1));
            }
        }
    }

    /** @param list<string> $keys */
    private function deleteByKind(string $kind, array $keys): bool
    {
        foreach (array_chunk($keys, self::BATCH_SIZE) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $parameters = [$this->namespace, $kind, ...$chunk];
            if (!$this->pdo->prepare(
                "DELETE FROM {$this->table} WHERE namespace = ? AND kind = ? AND cache_key IN ({$marks})",
            )->execute($parameters)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $keys */
    private function deleteExpiredKeys(array $keys, int $cutoff): int
    {
        $deleted = 0;
        foreach (array_chunk($keys, self::BATCH_SIZE) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $statement = $this->pdo->prepare(
                "DELETE FROM {$this->table} WHERE namespace = ? AND kind = ? "
                . "AND expires IS NOT NULL AND expires <= ? AND cache_key IN ({$marks})",
            );
            if (!$statement->execute([$this->namespace, self::KIND_DATA, $cutoff, ...$chunk])) {
                return $deleted;
            }
            $deleted += $statement->rowCount();
        }

        return $deleted;
    }

    /**
     * @param list<string> $keys
     * @return array<string, array{payload:string, expires:int|null}>
     * @throws CacheBackendException
     */
    private function fetchRows(string $kind, array $keys): array
    {
        $rows = [];
        $maxPayloadBytes = $kind === self::KIND_DATA ? $this->options()->maxPayloadBytes : 32;
        foreach (array_chunk($keys, self::BATCH_SIZE) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $statement = $this->pdo->prepare(
                "SELECT cache_key, payload, expires FROM {$this->table} "
                . "WHERE namespace = ? AND kind = ? AND cache_key IN ({$marks})",
            );
            $statement->execute([$this->namespace, $kind, ...$chunk]);
            foreach ($this->normalizeRows($statement->fetchAll(PDO::FETCH_ASSOC), $maxPayloadBytes) as $key => $row) {
                $rows[$key] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array{payload:string, expires:int|null} $row
     * @throws CacheBackendException
     */
    private function hydrate(string $key, array $row): ?CacheItem
    {
        $record = $this->recordFromRow($key, $row);

        return $record === null ? null : $this->genericItemFromRecord($key, $record);
    }

    /**
     * @param array<mixed> $records
     * @return array<string, array{payload:string, expires:int|null}>
     * @throws CacheBackendException
     */
    private function normalizeRows(array $records, ?int $maxPayloadBytes): array
    {
        $rows = [];
        foreach ($records as $row) {
            if (!is_array($row) || !is_string($row['cache_key'] ?? null)) {
                continue;
            }
            $payload = $this->readPayload($row['payload'] ?? null, $maxPayloadBytes);
            if ($payload === null) {
                continue;
            }
            $rows[$row['cache_key']] = [
                'payload' => $payload,
                'expires' => is_numeric($row['expires'] ?? null) ? (int) $row['expires'] : null,
            ];
        }

        return $rows;
    }

    /** @throws CacheBackendException */
    private function readPayload(mixed $value, ?int $maxPayloadBytes): ?string
    {
        $payload = AdapterValueNormalizer::pdoPayload($value, $maxPayloadBytes);
        if ($payload === null && $this->requiresValidRecords) {
            throw new CacheBackendException('The database returned an invalid cache payload.');
        }

        return $payload;
    }

    /**
     * @param list<array{0:string, 1:string, 2:string, 3:int|null}> $rows
     * @throws PDOException
     */
    private function upsertChunk(array $rows): bool
    {
        if (!in_array($this->driver, ['pgsql', 'sqlite', 'mysql', 'mariadb'], true)) {
            return $this->upsertGenericRows($rows);
        }

        $values = implode(',', array_fill(0, count($rows), '(?, ?, ?, ?, ?)'));
        $suffix = in_array($this->driver, ['pgsql', 'sqlite'], true)
            ? 'ON CONFLICT (namespace, kind, cache_key) DO UPDATE SET '
                . 'payload = EXCLUDED.payload, expires = EXCLUDED.expires'
            : 'ON DUPLICATE KEY UPDATE payload = VALUES(payload), expires = VALUES(expires)';
        $parameters = [];
        foreach ($rows as [$kind, $key, $payload, $expires]) {
            array_push($parameters, $this->namespace, $kind, $key, $payload, $expires);
        }

        $statement = $this->pdo->prepare(
            "INSERT INTO {$this->table} (namespace, kind, cache_key, payload, expires) "
            . "VALUES {$values} {$suffix}",
        );

        if ($this->driver !== 'pgsql') {
            return $statement->execute($parameters);
        }

        foreach ($rows as $index => [$kind, $key, $payload, $expires]) {
            $offset = $index * 5;
            $statement->bindValue($offset + 1, $this->namespace, PDO::PARAM_STR);
            $statement->bindValue($offset + 2, $kind, PDO::PARAM_STR);
            $statement->bindValue($offset + 3, $key, PDO::PARAM_STR);
            $statement->bindValue($offset + 4, $payload, PDO::PARAM_LOB);
            $this->bindExpiration($statement, $offset + 5, $expires);
        }

        return $statement->execute();
    }

    /**
     * @param list<array{0:string, 1:string, 2:string, 3:int|null}> $rows
     * @throws PDOException
     */
    private function upsertGenericRows(array $rows): bool
    {
        $this->pdo->beginTransaction();

        try {
            foreach ($rows as [$kind, $key, $payload, $expires]) {
                $update = $this->pdo->prepare(
                    "UPDATE {$this->table} SET payload = ?, expires = ? "
                    . 'WHERE namespace = ? AND kind = ? AND cache_key = ?',
                );
                $update->execute([$payload, $expires, $this->namespace, $kind, $key]);
                if ($update->rowCount() === 0) {
                    $exists = $this->pdo->prepare(
                        "SELECT 1 FROM {$this->table} WHERE namespace = ? AND kind = ? AND cache_key = ?",
                    );
                    $exists->execute([$this->namespace, $kind, $key]);
                    if ($exists->fetchColumn() !== false) {
                        continue;
                    }
                    $this->pdo->prepare(
                        "INSERT INTO {$this->table} (namespace, kind, cache_key, payload, expires) "
                        . 'VALUES (?, ?, ?, ?, ?)',
                    )->execute([$this->namespace, $kind, $key, $payload, $expires]);
                }
            }

            return $this->pdo->commit();
        } catch (PDOException $failure) {
            $this->rollbackAtomicTransaction(false);

            throw $failure;
        }
    }

    /** @param list<array{0:string, 1:string, 2:string, 3:int|null}> $rows */
    private function upsertRows(array $rows): bool
    {
        return array_all(
            array_chunk($rows, self::BATCH_SIZE),
            fn(array $chunk): bool => $this->upsertChunk($chunk),
        );
    }
}
