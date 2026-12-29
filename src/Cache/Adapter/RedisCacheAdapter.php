<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\CacheRecord;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Infocyph\CacheLayer\Support\RedisConnection;
use Infocyph\CacheLayer\Support\RedisValueGuard;
use InvalidArgumentException;
use Psr\Cache\CacheItemInterface;
use RuntimeException;

/**
 * Redis-based cache adapter implementation.
 *
 * This adapter uses Redis to provide high-performance distributed caching.
 * It supports both standalone Redis instances and Redis clusters,
 * making it suitable for production environments with multiple web servers.
 *
 * This This adapter requires the phpredis extension to be installed.
     * @param string $namespace A namespace prefix to avoid key collisions.
     * @param string $dsn The Redis connection DSN (e.g., 'redis://127.0.0.1:6379').
     * @param \Redis|null $client Optional pre-configured Redis client instance.
 */
class RedisCacheAdapter extends AbstractCacheAdapter implements AtomicCachePoolInterface
{
    private const string COMPARE_AND_SET_SCRIPT = <<<'LUA'
local current = redis.call('GET', KEYS[1])
if not current or current ~= ARGV[1] then
    return 0
end
local ttl = tonumber(ARGV[3])
if ttl and ttl > 0 then
    redis.call('SET', KEYS[1], ARGV[2], 'EX', ttl)
else
    redis.call('SET', KEYS[1], ARGV[2])
end
return 1
LUA;

    private const string GET_AND_DELETE_SCRIPT = <<<'LUA'
local value = redis.call('GET', KEYS[1])
if not value then
    return 0
end
redis.call('DEL', KEYS[1])
return value
LUA;

    private const string REPLACE_STALE_SCRIPT = <<<'LUA'
local current = redis.call('GET', KEYS[1])
if current and current ~= ARGV[1] then
    return 0
end
if tonumber(ARGV[3]) > 0 then
    redis.call('SET', KEYS[1], ARGV[2], 'EX', tonumber(ARGV[3]))
else
    redis.call('SET', KEYS[1], ARGV[2])
end
return 1
LUA;

    private readonly string $ns;

    private readonly \Redis $redis;

    /**
     * Creates a new Redis cache adapter.
     *
     *
     * @throws RuntimeException If the phpredis extension is not loaded.
     * @param string $namespace A namespace prefix to avoid key collisions.
     * @param string $dsn The Redis connection DSN (e.g., 'redis://127.0.0.1:6379').
     * @param \Redis|null $client Optional pre-configured Redis client instance.
     * @throws CacheInvalidArgumentException
     */
    public function __construct(
        string $namespace = 'default',
        #[\SensitiveParameter]
        string $dsn = 'redis://127.0.0.1:6379',
        ?\Redis $client = null,
    ) {
        if (!class_exists(\Redis::class)) {
            throw new RuntimeException('phpredis extension not loaded');
        }

        $this->ns = CacheInput::namespace($namespace);
        $this->redis = $client ?? $this->connect($dsn);
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function atomicCompareAndSet(
        string $key,
        mixed $expected,
        CacheItemInterface $replacement,
    ): bool {
        if (!$this->supportsItem($replacement)) {
            throw new CacheInvalidArgumentException('The cache item belongs to another pool.');
        }

        $expiration = CachePayloadCodec::expirationFromItem($replacement);
        $ttl = $expiration['ttl'];
        if ($ttl !== null && $ttl <= 0) {
            return false;
        }

        $mapped = $this->map($key);
        $existing = RedisValueGuard::read($this->redis, $mapped);
        if (!is_string($existing)) {
            return false;
        }
        $record = $this->decodeRecordFromBlob($existing, $key);
        if (!$record instanceof CacheRecord || $record->tags !== [] || $record->value !== $expected) {
            return false;
        }

        $blob = $this->encodeItem($replacement, $expiration['expiresAt']);

        return RedisValueGuard::conditionalResult($this->evaluateScript(
            self::COMPARE_AND_SET_SCRIPT,
            [$mapped, $existing, $blob, (string) ($ttl ?? 0)],
            1,
        ));
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function atomicGetAndDelete(string $key): CacheItemInterface
    {
        $this->discardDeferredKey($key);

        if ($this->requiresValidRecords) {
            return $this->consumeRequiredRecord($key);
        }

        $raw = $this->evaluateScript(self::GET_AND_DELETE_SCRIPT, [$this->map($key)], 1);
        if ($raw === 0) {
            return $this->genericMiss($key);
        }
        if (!is_string($raw)) {
            throw new RuntimeException('Redis atomic consume returned an invalid result.');
        }

        $record = $this->decodeRecordFromBlob($raw, $key);
        if (!$record instanceof CacheRecord || !$this->recordTagsAreCurrent($record)) {
            return $this->genericMiss($key);
        }

        return $this->genericItemFromRecord($key, $record);
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function atomicSetIfAbsent(CacheItemInterface $item): bool
    {
        if (!$this->supportsItem($item)) {
            throw new CacheInvalidArgumentException('The cache item belongs to another pool.');
        }

        $expiration = CachePayloadCodec::expirationFromItem($item);
        $ttl = $expiration['ttl'];
        if ($ttl !== null && $ttl <= 0) {
            return false;
        }

        $key = $this->map($item->getKey());
        $blob = $this->encodeItem($item, $expiration['expiresAt']);
        $options = ['nx'];
        if ($ttl !== null) {
            $options['ex'] = max(1, $ttl);
        }
        if (RedisValueGuard::setNx($this->redis, $key, $blob, $options)) {
            return true;
        }

        $existing = RedisValueGuard::read($this->redis, $key);
        if (!is_string($existing)) {
            return RedisValueGuard::setNx($this->redis, $key, $blob, $options);
        }

        $record = $this->decodeRecordFromBlob($existing, $item->getKey());
        if ($record instanceof CacheRecord && $this->recordTagsAreCurrent($record)) {
            return false;
        }

        return RedisValueGuard::conditionalResult($this->evaluateScript(
            self::REPLACE_STALE_SCRIPT,
            [$key, $existing, $blob, (string) ($ttl ?? 0)],
            1,
        ));
    }

    #[\Override]
    public function clear(): bool
    {
        foreach ([$this->ns . ':d:*', $this->ns . ':m:*'] as $pattern) {
            $cursor = null;
            do {
                $keys = $this->redis->scan($cursor, $pattern, 1000);
                if ($keys !== false && $keys !== [] && !self::deleteSucceeded($this->redis->del($keys))) {
                    return false;
                }
            } while ($cursor !== 0 && $cursor !== null);
        }
        $this->clearDeferred();

        return true;
    }

    #[\Override]
    public function deleteItem(string $key): bool
    {
        $this->discardDeferredKey($key);

        return self::deleteSucceeded($this->redis->del($this->map($key)));
    }

    /**
     * @param array $keys The keys argument.
     * @phpstan-param array<array-key, string> $keys
     */
    #[\Override]
    public function deleteItems(array $keys): bool
    {
        $this->discardDeferredKeys($keys);

        if ($keys === []) {
            return true;
        }

        $full = array_map($this->map(...), array_values($keys));

        return self::deleteSucceeded($this->redis->del($full));
    }

    public function getClient(): \Redis
    {
        return $this->redis;
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function getItem(string $key): CacheItem
    {
        $mapped = $this->map($key);
        $raw = AdapterValueNormalizer::nullableString(
            $this->requiresValidRecords ? RedisValueGuard::read($this->redis, $mapped) : $this->redis->get($mapped),
        );
        if ($raw !== null) {
            $record = $this->decodeRecordFromBlob($raw, $key);
            if ($record !== null) {
                return $this->genericItemFromRecord($key, $record);
            }
            RedisValueGuard::deleteIfUnchanged($this->redis, $mapped, $raw, $this->options()->redisScriptCache);
        }

        return $this->genericMiss($key);
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     * @throws RuntimeException
     */
    #[\Override]
    public function getTagGenerations(array $tags): array
    {
        if ($tags === []) {
            return [];
        }

        $values = AdapterValueNormalizer::requireBatch($this->redis->mget(array_map($this->mapTag(...), $tags)), count($tags));
        $generations = [];
        $missing = [];
        foreach ($tags as $index => $tag) {
            $value = $values[$index] ?? null;
            $generation = self::normalizeGeneration($value);
            if ($generation === null) {
                $missing[$tag] = $value;

                continue;
            }
            $generations[$tag] = $generation;
        }

        return $generations + $this->initializeTagGenerations($missing);
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function hasItem(string $key): bool
    {
        return $this->getItem($key)->isHit();
    }

    /**
     * @param array $keys The keys argument.
     * @phpstan-param list<string> $keys
     * @phpstan-return array<string, CacheItem>
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function multiFetch(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $prefixed = array_map($this->map(...), $keys);
        $rawVals = AdapterValueNormalizer::requireBatch(
            $this->requiresValidRecords
                ? $this->evaluateScript(RedisValueGuard::READ_STRING_BATCH_SCRIPT, $prefixed, count($prefixed))
                : $this->redis->mget($prefixed),
            count($keys),
        );

        $items = [];
        $stale = [];
        foreach ($keys as $idx => $k) {
            $v = $rawVals[$idx] ?? null;
            if (!is_string($v)) {
                $items[$k] = new CacheItem($this, $k);

                continue;
            }

            $record = $this->decodeRecordFromBlob($v, $k);
            if ($record !== null) {
                $items[$k] = $this->genericItemFromRecord($k, $record);

                continue;
            }
            $stale[] = [$this->map($k), $v];
            $items[$k] = new CacheItem($this, $k);
        }

        foreach ($stale as [$mapped, $observed]) {
            RedisValueGuard::deleteIfUnchanged($this->redis, $mapped, $observed, $this->options()->redisScriptCache);
        }

        return $items;
    }

    /** @param list<string> $tags */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        if ($tags === []) {
            return true;
        }
        $generations = [];
        foreach ($tags as $tag) {
            $generations[$this->mapTag($tag)] = self::newGeneration();
        }

        return $this->redis->mset($generations) === true;
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        if (!$this->supportsItem($item)) {
            throw new CacheInvalidArgumentException('The cache item belongs to another pool.');
        }

        $expires = CachePayloadCodec::expirationFromItem($item);
        $ttl = $expires['ttl'];
        if ($ttl !== null && $ttl <= 0) {
            $this->redis->del($this->map($item->getKey()));

            return true;
        }

        $blob = $this->encodeItem($item, $expires['expiresAt']);

        $key = $this->map($item->getKey());

        return ($ttl === null ? $this->redis->set($key, $blob) : $this->redis->setex($key, max(1, $ttl), $blob)) === true;
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws CacheInvalidArgumentException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function saveItems(array $items): bool
    {
        if (!$this->supportsItems($items)) {
            return false;
        }

        $plain = [];
        $expiring = [];
        $expired = [];
        foreach ($items as $item) {
            $expiration = CachePayloadCodec::expirationFromItem($item);
            $key = $this->map($item->getKey());
            $ttl = $expiration['ttl'];
            if ($ttl === null) {
                $plain[$key] = $this->encodeItem($item, $expiration['expiresAt']);

                continue;
            }
            if ($ttl <= 0) {
                $expired[] = $key;

                continue;
            }
            $expiring[] = [$key, $ttl, $this->encodeItem($item, $expiration['expiresAt'])];
        }

        if ($expired !== [] && !self::deleteSucceeded($this->redis->del($expired))) {
            return false;
        }

        return ($plain === [] || $this->redis->mset($plain) === true)
            && ($expiring === [] || RedisConnection::writeExpiring($this->redis, $expiring, $this->options()->redisPipelineChunkSize));
    }

    /** @throws RuntimeException */
    #[\Override]
    protected function decodeRecordFromBlob(string $blob, ?string $key = null): ?CacheRecord
    {
        return $this->decodeStateRecord($blob, $key);
    }

    private static function deleteSucceeded(mixed $result): bool
    {
        return is_int($result) && $result >= 0;
    }

    /**
     * @throws RuntimeException
     */
    private function connect(#[\SensitiveParameter] string $dsn): \Redis
    {
        try {
            return RedisConnection::connect($dsn);
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException('Invalid Redis-compatible DSN.', 0, $exception);
        }
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    private function consumeRequiredRecord(string $key): CacheItem
    {
        $mapped = $this->map($key);
        $raw = RedisValueGuard::read($this->redis, $mapped);
        if (!is_string($raw)) {
            return $this->genericMiss($key);
        }

        $record = $this->decodeStateRecord($raw, $key);
        if (!$record instanceof CacheRecord) {
            return $this->genericMiss($key);
        }

        $tagKeys = array_map(fn(int|string $tag): string => $this->mapTag((string) $tag), array_keys($record->tags));
        $deleted = RedisValueGuard::conditionalDeletionResult($this->evaluateScript(
            RedisValueGuard::DELETE_IF_UNCHANGED_SCRIPT,
            [$mapped, ...$tagKeys, $raw, ...array_values($record->tags)],
            1 + count($tagKeys),
        ));
        if ($deleted === null) {
            return $this->genericMiss($key);
        }
        if (!$deleted) {
            throw new RuntimeException('The cache record changed during atomic consumption.');
        }

        return $this->genericItemFromRecord($key, $record);
    }

    /**
     * @param list<string> $arguments
     * @throws RuntimeException
     */
    private function evaluateScript(string $script, array $arguments, int $numKeys): mixed
    {
        return $this->options()->redisScriptCache
            ? RedisValueGuard::evaluateScript($this->redis, $script, $arguments, $numKeys, true)
            : $this->redis->eval($script, $arguments, $numKeys);
    }

    /**
     * @throws RuntimeException
     */
    private function initializeTagGeneration(string $tag, mixed $observed): string
    {
        $candidate = self::newGeneration();
        $key = $this->mapTag($tag);
        $current = is_string($observed)
            ? RedisValueGuard::replaceIfUnchanged($this->redis, $key, $observed, $candidate, $this->options()->redisScriptCache)
            : false;
        if ($current === false) {
            $stored = $this->redis->set($key, $candidate, ['nx']);
            $current = $stored ? $candidate : $this->redis->get($key);
        }

        $generation = self::normalizeGeneration($current);
        if ($generation === null) {
            throw new RuntimeException('Unable to initialize Redis tag generation.');
        }

        return $generation;
    }

    /**
     * @param array<int|string, mixed> $missing
     * @return array<int|string, string>
     * @throws RuntimeException
     */
    private function initializeTagGenerations(array $missing): array
    {
        $generations = [];
        foreach ($missing as $tag => $value) {
            $generations[$tag] = $this->initializeTagGeneration((string) $tag, $value);
        }

        return $generations;
    }

    private function map(string $key): string
    {
        return $this->ns . ':d:' . $key;
    }

    private function mapTag(string $tag): string
    {
        return $this->ns . ':m:tag:' . $tag;
    }

    /**
     * @throws RuntimeException
     */
    private function recordTagsAreCurrent(CacheRecord $record): bool
    {
        if ($record->tags === []) {
            return true;
        }

        $current = $this->getTagGenerations(array_map(static fn(int|string $tag): string => (string) $tag, array_keys($record->tags)));
        foreach ($record->tags as $tag => $generation) {
            $tag = (string) $tag;
            if (($current[$tag] ?? null) !== $generation) {
                return false;
            }
        }

        return true;
    }
}
