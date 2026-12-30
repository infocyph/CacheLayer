<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache;

use Closure;
use Infocyph\CacheLayer\Cache\Adapter\AbstractCacheAdapter;
use Infocyph\CacheLayer\Cache\Adapter\InternalCachePoolInterface;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Cache\Lock\FileLockProvider;
use Infocyph\CacheLayer\Cache\Lock\LockProviderInterface;
use Infocyph\CacheLayer\Cache\Lock\MemcachedLockProvider;
use Infocyph\CacheLayer\Cache\Lock\PdoLockProvider;
use Infocyph\CacheLayer\Cache\Lock\RedisLockProvider;
use Infocyph\CacheLayer\Cache\Metrics\CacheMetricsCollectorInterface;
use Infocyph\CacheLayer\Cache\Metrics\InMemoryCacheMetricsCollector;
use Infocyph\CacheLayer\Cache\Tiering\TieredPoolFactory;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Infocyph\CacheLayer\Support\OptionalCassandra;
use MongoDB\Client;
use Psr\Cache\CacheItemInterface;
use Throwable;

final class Cache implements AuthenticationStateCacheInterface, AtomicCacheProviderInterface
{
    use CacheBackendOperations;
    use ResolvesCacheValues;

    private readonly bool $authoritative;

    private readonly CacheOptions $options;

    private ?AtomicCache $atomicCapability = null;

    private bool $authenticationStateLockCapable;

    private LockProviderInterface $lockProvider;

    private ?Closure $metricsExportHook = null;

    /**
     * @throws CacheInvalidArgumentException
     * @throws \LogicException
     */
    public function __construct(
        private readonly InternalCachePoolInterface $adapter,
        ?LockProviderInterface $lockProvider = null,
        private ?CacheMetricsCollectorInterface $metrics = new InMemoryCacheMetricsCollector(),
        ?CacheOptions $options = null,
        private readonly string $namespace = 'default',
    ) {
        CacheInput::namespace($namespace);
        $this->authoritative = match (true) {
            $adapter instanceof \Infocyph\CacheLayer\Node\Adapter\NodeCacheAdapter => $adapter->isAuthoritative(),
            $adapter instanceof Adapter\ArrayCacheAdapter => $adapter->supportsAtomicCache(),
            $adapter instanceof Adapter\TieredCacheAdapter,
            $adapter instanceof Adapter\WeakMapCacheAdapter,
            $adapter instanceof Adapter\NullCacheAdapter => false,
            default => true,
        };
        $this->lockProvider = $lockProvider ?? new FileLockProvider();
        $this->authenticationStateLockCapable = $lockProvider !== null;
        $this->options = $options ?? new CacheOptions();
        if ($adapter instanceof AbstractCacheAdapter) {
            $adapter->configureOptions($this->options);
            $adapter->configureStorageIdentity($namespace);
        }
    }

    /**
     * @throws \RuntimeException
     * @throws CacheInvalidArgumentException
     * @throws \LogicException
     */
    public static function apcu(string $namespace = 'default', ?CacheOptions $options = null, bool $atomicMode = false): self
    {
        return new self(
            new Adapter\ApcuCacheAdapter($namespace, $atomicMode),
            new FileLockProvider(),
            options: $options,
            namespace: $namespace,
        );
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     */
    public static function file(
        string $namespace = 'default',
        ?string $dir = null,
        ?CacheOptions $options = null,
    ): self {
        return new self(
            new Adapter\FileCacheAdapter($namespace, $dir),
            new FileLockProvider(),
            options: $options,
            namespace: $namespace,
        );
    }

    /**
     * @param list<array{0:string, 1:int, 2:int}> $servers
     * @throws \RuntimeException
     * @throws CacheInvalidArgumentException
     * @throws \LogicException
     */
    public static function memcached(
        string $namespace = 'default',
        array $servers = [['127.0.0.1', 11211, 0]],
        ?\Memcached $client = null,
        ?CacheOptions $options = null,
    ): self {
        $adapter = new Adapter\MemcachedCacheAdapter($namespace, $servers, $client);

        return new self(
            $adapter,
            new MemcachedLockProvider($adapter->getClient()),
            options: $options,
            namespace: $namespace,
        );
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \LogicException
     */
    public static function memory(
        string $namespace = 'default',
        ?CacheOptions $options = null,
        ?int $maxEntries = null,
        ?int $maxRetainedBytes = null,
        ?int $maxTagGenerations = null,
        bool $nativeScalarReads = false,
        bool $lru = false,
    ): self {
        return new self(
            new Adapter\ArrayCacheAdapter($namespace, $maxEntries, $maxRetainedBytes, $maxTagGenerations, $nativeScalarReads, $lru),
            new FileLockProvider(),
            options: $options,
            namespace: $namespace,
        );
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     */
    public static function mongodb(
        string $namespace = 'default',
        ?object $collection = null,
        ?object $client = null,
        string $database = 'cachelayer',
        string $collectionName = 'entries',
        #[\SensitiveParameter]
        string $uri = 'mongodb://127.0.0.1:27017',
        ?CacheOptions $options = null,
    ): self {
        if ($collection !== null) {
            return new self(
                new Adapter\MongoDbCacheAdapter($collection, $namespace),
                options: $options,
                namespace: $namespace,
            );
        }
        if ($client === null) {
            if (!class_exists(Client::class)) {
                throw new CacheInvalidArgumentException(
                    'mongodb/mongodb is required unless a collection/client is provided.',
                );
            }

            try {
                $client = new Client($uri);
            } catch (Throwable) {
                throw new CacheInvalidArgumentException('Unable to create MongoDB client from the configured URI.');
            }
        }

        return new self(
            Adapter\MongoDbCacheAdapter::fromClient($client, $database, $collectionName, $namespace),
            options: $options,
            namespace: $namespace,
        );
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \LogicException
     */
    public static function nullStore(?CacheOptions $options = null): self
    {
        return new self(new Adapter\NullCacheAdapter(), options: $options, namespace: 'null');
    }

    /**
     * @throws \RuntimeException
     * @throws CacheInvalidArgumentException
     * @throws \Infocyph\CacheLayer\Cache\Lock\UnsupportedPdoLockDriver
     * @throws \LogicException
     */
    public static function pdo(
        string $namespace = 'default',
        #[\SensitiveParameter]
        ?string $dsn = null,
        ?string $username = null,
        #[\SensitiveParameter]
        ?string $password = null,
        ?\PDO $pdo = null,
        string $table = 'cachelayer_entries',
        ?CacheOptions $options = null,
    ): self {
        $adapter = new Adapter\PdoCacheAdapter($namespace, $dsn, $username, $password, $pdo, $table);

        return new self(
            $adapter,
            new PdoLockProvider($adapter->getClient()),
            options: $options,
            namespace: $namespace,
        );
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     */
    public static function phpFiles(
        string $namespace = 'default',
        ?string $dir = null,
        ?CacheOptions $options = null,
    ): self {
        return new self(
            new Adapter\PhpFilesCacheAdapter($namespace, $dir),
            new FileLockProvider(),
            options: $options,
            namespace: $namespace,
        );
    }

    /**
     * @throws \RuntimeException
     * @throws CacheInvalidArgumentException
     * @throws \LogicException
     */
    public static function redis(
        string $namespace = 'default',
        #[\SensitiveParameter]
        string $dsn = 'redis://127.0.0.1:6379',
        ?\Redis $client = null,
        ?CacheOptions $options = null,
    ): self {
        $adapter = new Adapter\RedisCacheAdapter($namespace, $dsn, $client);

        return new self(
            $adapter,
            new RedisLockProvider($adapter->getClient()),
            options: $options,
            namespace: $namespace,
        );
    }

    /**
     * @param list<string> $seeds
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     */
    public static function redisCluster(
        string $namespace = 'default',
        array $seeds = ['127.0.0.1:6379'],
        float $timeout = 1.0,
        float $readTimeout = 1.0,
        bool $persistent = false,
        ?object $client = null,
        ?CacheOptions $options = null,
    ): self {
        return new self(
            new Adapter\RedisClusterCacheAdapter(
                $namespace,
                $seeds,
                $timeout,
                $readTimeout,
                $persistent,
                $client,
            ),
            options: $options,
            namespace: $namespace,
        );
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     */
    public static function scylla(
        string $namespace = 'default',
        ?object $session = null,
        string $keyspace = 'cachelayer',
        string $table = 'cachelayer_entries',
        int $bucketCount = 128,
        ?CacheOptions $options = null,
        bool $atomicMode = false,
    ): self {
        if ($session === null) {
            if (!OptionalCassandra::available()) {
                throw new CacheInvalidArgumentException(
                    'ext-cassandra is required unless a ScyllaDB/Cassandra session is provided.',
                );
            }
            $session = OptionalCassandra::connect($keyspace);
        }

        return new self(
            new Adapter\ScyllaDbCacheAdapter($session, $keyspace, $table, $namespace, $bucketCount, $atomicMode),
            options: $options,
            namespace: $namespace,
        );
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     */
    public static function sharedMemory(
        string $namespace = 'default',
        int $segmentSize = 16_777_216,
        ?CacheOptions $options = null,
    ): self {
        return new self(
            new Adapter\SharedMemoryCacheAdapter($namespace, $segmentSize),
            new FileLockProvider(),
            options: $options,
            namespace: $namespace,
        );
    }

    /**
     * @throws \RuntimeException
     * @throws CacheInvalidArgumentException
     * @throws \Infocyph\CacheLayer\Cache\Lock\UnsupportedPdoLockDriver
     * @throws \LogicException
     */
    public static function sqlite(
        string $namespace = 'default',
        ?string $file = null,
        ?CacheOptions $options = null,
    ): self {
        $path = $file ?? Adapter\PdoCacheAdapter::defaultSqliteFileForNamespace($namespace);

        return self::pdo(namespace: $namespace, dsn: 'sqlite:' . $path, options: $options);
    }

    /**
     * @param list<InternalCachePoolInterface|array<string, mixed>> $tiers
     * @param array<array-key, mixed> $upperTierTtlSeconds
     * @param (callable(string): bool)|null $promoteKey
     * @throws CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public static function tiered(
        #[\SensitiveParameter]
        array $tiers,
        bool $writeToL1 = true,
        ?CacheOptions $options = null,
        string $namespace = 'tiered',
        bool $authoritativeOnly = false,
        array $upperTierTtlSeconds = [],
        bool $promoteOnRead = true,
        ?callable $promoteKey = null,
        bool $sharedRecovery = false,
    ): self {
        $metrics = new InMemoryCacheMetricsCollector();
        $activeTiers = $authoritativeOnly ? array_slice($tiers, -1, 1, true) : $tiers;

        return new self(
            new Adapter\TieredCacheAdapter(
                TieredPoolFactory::fromArray($activeTiers),
                $writeToL1,
                $metrics,
                $authoritativeOnly,
                $upperTierTtlSeconds,
                $promoteOnRead,
                $promoteKey === null ? null : $promoteKey(...),
                $sharedRecovery,
            ),
            metrics: $metrics,
            options: $options,
            namespace: $namespace,
        );
    }

    /**
     * @throws \RuntimeException
     * @throws CacheInvalidArgumentException
     * @throws \LogicException
     */
    public static function valkey(
        string $namespace = 'default',
        #[\SensitiveParameter]
        string $dsn = 'valkey://127.0.0.1:6379',
        ?\Redis $client = null,
        ?CacheOptions $options = null,
    ): self {
        $adapter = new Adapter\ValkeyCacheAdapter($namespace, $dsn, $client);

        return new self(
            $adapter,
            new RedisLockProvider($adapter->getClient()),
            options: $options,
            namespace: $namespace,
        );
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \LogicException
     */
    public static function weakMap(
        string $namespace = 'default',
        ?CacheOptions $options = null,
        ?int $maxEntries = null,
        ?int $maxRetainedBytes = null,
        ?int $maxTagGenerations = null,
    ): self {
        return new self(
            new Adapter\WeakMapCacheAdapter($namespace, $maxEntries, $maxRetainedBytes, $maxTagGenerations),
            new FileLockProvider(),
            options: $options,
            namespace: $namespace,
        );
    }

    #[\Override]
    public function atomic(): ?AtomicCacheInterface
    {
        return $this->atomicCapability ??= AtomicCache::fromAdapter($this->adapter, $this->options, $this->metrics);
    }

    /**
     * Value exchange is qualified on standalone Redis and Valkey pools.
     */
    public function atomicExchange(): ?AtomicCacheExchange
    {
        return $this->adapter instanceof Adapter\RedisCacheAdapter
            ? new AtomicCacheExchange($this->adapter, $this->options, $this->metrics)
            : null;
    }

    #[\Override]
    public function authenticationStateLock(): ?LockProviderInterface
    {
        return match ([$this->authenticationStateLockCapable, $this->authoritative]) {
            [true, true] => $this->lockProvider,
            default => null,
        };
    }

    /**
     * Serve subsequent disposable tiered reads from the final pool.
     * @throws \LogicException
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     */
    public function bypassUpperTierReads(): void
    {
        if (!$this->adapter instanceof Adapter\TieredCacheAdapter) {
            throw new \LogicException('Upper-tier bypass requires a tiered cache.');
        }

        $this->adapter->bypassUpperTierReads();
    }

    /**
     * @throws CacheBackendException
     */
    #[\Override]
    public function clear(): bool
    {
        return $this->backendBool(fn(): bool => $this->adapter->clear(), 'clear');
    }

    /**
     * @throws CacheBackendException
     */
    #[\Override]
    public function commit(): bool
    {
        return $this->backendBool(fn(): bool => $this->adapter->commit(), 'commit');
    }

    /**
     * Describe the effective adapter and lock scopes without probing the backend.
     * @return array{
     *     atomic: array{adapter: class-string, scope: string}|null,
     *     lock: array{provider: class-string, effectiveProvider: class-string, scope: string, expiringLease: bool|null}
     * }
     */
    public function coordinationCapabilities(): array
    {
        $this->atomic();
        $provider = $this->lockProvider;
        $effective = $provider;
        while ($effective instanceof PdoLockProvider) {
            $fallback = $effective->effectiveLockProvider();
            if ($fallback === $effective) {
                break;
            }
            $effective = $fallback;
        }
        [$scope, $expiring] = match ($effective::class) {
            FileLockProvider::class => ['filesystem', false],
            PdoLockProvider::class => ['pdo-session', false],
            RedisLockProvider::class => ['redis-primary-key', true],
            MemcachedLockProvider::class => ['memcached-key', true],
            default => ['provider-defined', null],
        };

        return [
            'atomic' => $this->atomicCapability?->describeAuthority(),
            'lock' => [
                'provider' => $provider::class,
                'effectiveProvider' => $effective::class,
                'scope' => $scope,
                'expiringLease' => $expiring,
            ],
        ];
    }

    /**
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function delete(string $key): bool
    {
        CacheInput::key($key);
        $deleted = $this->backendBool(fn(): bool => $this->adapter->deleteItem($key), 'delete');
        $this->metric('delete');

        return $deleted;
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function deleteItem(string $key): bool
    {
        return $this->delete($key);
    }

    /**
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function deleteItems(array $keys): bool
    {
        return $this->deleteKeys(CacheInput::keys($keys, $this->options->maxBatchKeys));
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        return $this->deleteKeys(CacheInput::keys($keys, $this->options->maxBatchKeys, checkTypesFirst: true));
    }

    #[\Override]
    public function exportMetrics(): array
    {
        $counters = $this->metrics?->export() ?? [];
        if ($this->metrics !== null && $this->options->detailedMetrics
            && ($this->adapter instanceof Adapter\ArrayCacheAdapter || $this->adapter instanceof Adapter\WeakMapCacheAdapter)) {
            $adapterClass = $this->adapter::class;
            $counters[$adapterClass] = $this->adapter->capacityMetrics() + ($counters[$adapterClass] ?? []);
        }
        $snapshot = $this->readableMetricsSnapshot($counters);
        if ($this->metricsExportHook !== null) {
            ($this->metricsExportHook)($snapshot);
        }

        return $snapshot;
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        $this->metric('get');
        $item = $this->getItem($key);
        if (!$item->isHit()) {
            $this->metric('get_miss');

            return $default;
        }
        $this->metric('get_hit');

        return $item->get();
    }

    /**
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function getItem(string $key): CacheItemInterface
    {
        CacheInput::key($key);

        try {
            $item = $this->options->detailedMetrics && $this->metrics !== null
                ? $this->timeBackendCall(fn(): CacheItemInterface => $this->adapter->getItem($key), 'read')
                : $this->adapter->getItem($key);
        } catch (Throwable $failure) {
            $this->reportBackendFailure($failure);
            $item = $this->miss($key);
        }

        return $this->validateTagSnapshot($item);
    }

    /**
     * @return iterable<string, CacheItemInterface>
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function getItems(array $keys = []): iterable
    {
        $keys = CacheInput::keys($keys, $this->options->maxBatchKeys);

        return CacheBatchResults::items($keys, $this->fetchItems($keys));
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $keys = CacheInput::keys($keys, $this->options->maxBatchKeys, checkTypesFirst: true);

        return CacheBatchResults::values($keys, $this->fetchItems($keys), $default);
    }

    /**
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function has(string $key): bool
    {
        return $this->hasItem($key);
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

    #[\Override]
    public function hasPayloadIntegrity(): bool
    {
        return $this->options->integrityKey !== null;
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function invalidateTag(string $tag): bool
    {
        return $this->invalidateTags([$tag]);
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function invalidateTags(array $tags): bool
    {
        $tags = CacheInput::tags($tags);
        $invalidated = $this->backendBool(fn(): bool => $this->adapter->rotateTagGenerations($tags), 'invalidate_tags');
        $this->metric(count($tags) === 1 ? 'tag_invalidate' : 'tag_invalidate_batch');

        return $invalidated;
    }

    #[\Override]
    public function isAuthoritative(): bool
    {
        return $this->authoritative;
    }

    #[\Override]
    public function isFailOpen(): bool
    {
        return $this->options->failOpen;
    }

    /**
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function offsetExists(mixed $offset): bool
    {
        return $this->has($this->requireStringOffset($offset));
    }

    /**
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function offsetGet(mixed $offset): mixed
    {
        return $this->get($this->requireStringOffset($offset));
    }

    /**
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->set($this->requireStringOffset($offset), $value);
    }

    /**
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function offsetUnset(mixed $offset): void
    {
        $this->delete($this->requireStringOffset($offset));
    }

    /**
     * Discard the upper-tier contents and restore normal reads after recovery.
     * @throws \LogicException
     * @throws CacheBackendException
     */
    public function reconcileUpperTiers(): bool
    {
        if (!$this->adapter instanceof Adapter\TieredCacheAdapter) {
            throw new \LogicException('Upper-tier recovery requires a tiered cache.');
        }

        return $this->backendBool($this->adapter->reconcileUpperTiers(...), 'reconcile_upper_tiers');
    }

    /**
     * @throws CacheBackendException
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        return $this->backendBool(fn(): bool => $this->adapter->save($item), 'write');
    }

    /**
     * @throws CacheBackendException
     */
    #[\Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->backendBool(fn(): bool => $this->adapter->saveDeferred($item), 'queue_write');
    }

    /**
     * @param int|\DateInterval|\DateTimeInterface|null $ttl
     * @throws CacheInvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function set(string $key, mixed $value, mixed $ttl = null): bool
    {
        CacheInput::key($key);
        $ttlSeconds = CacheInput::ttl($ttl);
        if ($ttlSeconds !== null && $ttlSeconds <= 0) {
            return $this->delete($key);
        }

        $item = $this->miss($key)->set($value)->expiresAfter($ttlSeconds);
        $saved = $this->save($item);
        $this->metric('set');

        return $saved;
    }

    #[\Override]
    public function setLockProvider(LockProviderInterface $lockProvider): self
    {
        $this->lockProvider = $lockProvider;
        $this->authenticationStateLockCapable = true;

        return $this;
    }

    #[\Override]
    public function setMetricsCollector(?CacheMetricsCollectorInterface $metrics): self
    {
        $this->metrics = $metrics;
        $this->atomicCapability?->setMetricsCollector($metrics);

        return $this;
    }

    #[\Override]
    public function setMetricsExportHook(?callable $hook): self
    {
        $this->metricsExportHook = $hook === null ? null : Closure::fromCallable($hook);

        return $this;
    }

    /**
     * @param iterable<mixed, mixed> $values
     * @param int|\DateInterval|\DateTimeInterface|null $ttl
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function setMultiple(iterable $values, mixed $ttl = null): bool
    {
        $normalized = [];
        foreach (CacheInput::boundedBatch($values, $this->options->maxBatchKeys) as $key => $value) {
            if (!is_string($key) && !is_int($key)) {
                throw new CacheInvalidArgumentException('Bulk cache keys must be strings or integers.');
            }
            $key = (string) $key;
            CacheInput::key($key);
            $normalized[] = [$key, $value];
        }
        $ttlSeconds = CacheInput::ttl($ttl);
        if ($ttlSeconds !== null && $ttlSeconds <= 0) {
            return $this->deleteItems(array_column($normalized, 0));
        }

        $items = [];
        foreach ($normalized as [$key, $value]) {
            $items["key:\0" . $key] = $this->adapter->createItem($key)->set($value)->expiresAfter($ttlSeconds);
        }
        $saved = $this->backendBool(fn(): bool => $this->adapter->saveItems($items), 'write_batch');
        $this->metric('set_batch');
        $this->metric('set_batch_keys', count($items));

        return $saved;
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws CacheBackendException
     */
    #[\Override]
    public function setTagged(string $key, mixed $value, array $tags, mixed $ttl = null): bool
    {
        CacheInput::key($key);
        $tags = CacheInput::tags($tags);
        $ttlSeconds = CacheInput::ttl($ttl);
        if ($ttlSeconds !== null && $ttlSeconds <= 0) {
            return $this->delete($key);
        }

        $generations = $this->captureTagGenerations($tags);
        if ($generations === null) {
            return false;
        }

        return $this->setTaggedWithGenerations($key, $value, $generations, $ttlSeconds);
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function useMemcachedLock(?\Memcached $client = null, string $prefix = 'cachelayer:lock:'): self
    {
        if (!$client instanceof \Memcached) {
            throw new CacheInvalidArgumentException('A Memcached client is required.');
        }

        return $this->setLockProvider(new MemcachedLockProvider($client, $prefix));
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function useRedisLock(?\Redis $client = null, string $prefix = 'cachelayer:lock:'): self
    {
        if (!$client instanceof \Redis) {
            throw new CacheInvalidArgumentException('A Redis client is required.');
        }

        return $this->setLockProvider(new RedisLockProvider($client, $prefix));
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function useValkeyLock(?\Redis $client = null, string $prefix = 'cachelayer:lock:'): self
    {
        return $this->useRedisLock($client, $prefix);
    }

    /**
     * Share a bounded read memo within one host-owned request or job.
     * @template T
     * @param callable(self): T $request
     * @return T
     * @throws CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function withRequestMemo(callable $request, int $maxEntries = 128, int $maxRetainedBytes = 1_048_576): mixed
    {
        $memo = new Adapter\ArrayCacheAdapter('request-memo', $maxEntries, $maxRetainedBytes);
        $adapter = new Adapter\TieredCacheAdapter(
            [$memo, $this->adapter],
            writeToL1: false,
            metrics: $this->metrics ?? new InMemoryCacheMetricsCollector(),
        );
        $scoped = new self($adapter, $this->lockProvider, $this->metrics, $this->options, $this->namespace);

        try {
            return $request($scoped);
        } finally {
            $adapter->releaseRequestMemo();
        }
    }

    /**
     * @param callable(): bool $operation
     * @throws CacheBackendException
     */
    private function backendBool(callable $operation, string $name): bool
    {
        $result = $this->backend($operation, null, $name);
        if ($result === false) {
            $this->metric('backend_failure');
        }

        return $result === true;
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>|null
     * @throws CacheBackendException
     */
    private function captureTagGenerations(array $tags): ?array
    {
        if ($tags === []) {
            return [];
        }

        $stored = $this->backend(
            fn(): array => $this->adapter->getTagGenerations($tags),
            null,
            'tag_generations',
        );
        if (!is_array($stored)) {
            return null;
        }

        $generations = [];
        foreach ($tags as $tag) {
            $generation = CacheInput::normalizeGeneration($stored[$tag] ?? null);
            if ($generation === null) {
                return null;
            }
            $generations[$tag] = $generation;
        }

        return $generations;
    }

    /**
     * @param list<string> $keys
     * @throws CacheBackendException
     */
    private function deleteKeys(array $keys): bool
    {
        $deleted = $this->backendBool(fn(): bool => $this->adapter->deleteItems($keys), 'delete_batch');
        $this->metric('delete_batch');
        $this->metric('delete_batch_keys', count($keys));

        return $deleted;
    }

    /**
     * @param list<string> $keys
     * @return array<int|string, CacheItemInterface>
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    private function fetchItems(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $fetched = $this->backend(fn(): array => iterator_to_array($this->adapter->getItems($keys)), [], 'read_batch');
        $byKey = [];
        foreach ($fetched as $item) {
            $byKey[$item->getKey()] = $item;
        }
        $items = [];
        foreach ($keys as $key) {
            $items[$key] = $byKey[$key] ?? $this->miss($key);
        }
        $items = $this->validateTagSnapshots($items);
        if ($this->metrics !== null) {
            $hits = 0;
            foreach ($items as $item) {
                $hits += $item->isHit() ? 1 : 0;
            }
            $this->metric('get_batch');
            $this->metric('get_batch_keys', count($keys));
            $this->metric('get_batch_hits', $hits);
            $this->metric('get_batch_misses', count($keys) - $hits);
        }

        return $items;
    }

    /**
     * @param array<int|string, string> $tags
     * @return array<int|string, string>
     * @throws CacheBackendException
     */
    private function fetchTagGenerations(array $tags): array
    {
        $generations = $this->backend(
            fn(): array => $this->adapter->getTagGenerations(array_map(strval(...), array_keys($tags))),
            [],
            'tag_generations',
        );
        $this->metric('tag_generation_fetch_batch');

        return $generations;
    }

    private function miss(string $key): CacheItemInterface
    {
        return $this->adapter->createItem($key);
    }

    /**
     * @param array<string, array<string, int>> $snapshot
     * @return array<string, array<string, int>>
     */
    private function readableMetricsSnapshot(array $snapshot): array
    {
        $readable = [];
        foreach ($snapshot as $adapterClass => $counters) {
            $separator = strrpos($adapterClass, '\\');
            $short = $separator === false ? $adapterClass : substr($adapterClass, $separator + 1);
            $short = preg_replace('/CacheAdapter$/', '', $short) ?? $short;
            $name = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $short) ?? $short);
            $readable[$name] = $counters;
        }

        return $readable;
    }

    /**
     * @throws CacheInvalidArgumentException
     */
    private function requireStringOffset(mixed $offset): string
    {
        if (!is_string($offset)) {
            throw new CacheInvalidArgumentException('Cache array offsets must be strings.');
        }

        return $offset;
    }

    /**
     * @param array<int|string, string> $generations
     * @throws CacheInvalidArgumentException
     * @throws CacheBackendException
     */
    private function setTaggedWithGenerations(
        string $key,
        mixed $value,
        array $generations,
        ?int $ttlSeconds,
    ): bool {
        $item = $this->adapter->createItem($key);
        if (!$item instanceof CacheItem) {
            throw new CacheInvalidArgumentException('Tagged caching requires CacheLayer cache items.');
        }
        $item->set($value)->setTagGenerations($generations)->expiresAfter($ttlSeconds);
        $saved = $this->save($item);
        $this->metric('set_tagged');

        return $saved;
    }

    /**
     * @param array<int|string, string> $expected
     * @throws CacheBackendException
     */
    private function tagGenerationsUnchanged(array $expected): bool
    {
        if ($expected === []) {
            return true;
        }

        $current = $this->captureTagGenerations(array_map(
            static fn(int|string $tag): string => (string) $tag,
            array_keys($expected),
        ));

        return $current !== null && $current === $expected;
    }

    /**
     * @throws CacheBackendException
     */
    private function validateTagSnapshot(CacheItemInterface $item): CacheItemInterface
    {
        if (!$item instanceof CacheItem || !$item->isHit()) {
            return $item;
        }
        $snapshot = $item->getTagGenerations();
        if ($snapshot === []) {
            return $item;
        }

        return CacheBatchResults::tagSnapshotMatches($snapshot, $this->fetchTagGenerations($snapshot))
            ? $item
            : $this->miss($item->getKey());
    }

    /**
     * @param array<int|string, CacheItemInterface> $items
     * @return array<int|string, CacheItemInterface>
     * @throws CacheBackendException
     */
    private function validateTagSnapshots(array $items): array
    {
        $tags = CacheBatchResults::collectTagSnapshots($items);
        if ($tags === []) {
            return $items;
        }

        return CacheBatchResults::rejectStale($items, $this->fetchTagGenerations($tags), $this->miss(...));
    }
}
