<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\CacheRecord;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Infocyph\CacheLayer\Support\RedisValueGuard;
use InvalidArgumentException;
use Psr\Cache\CacheItemInterface;
use Redis;
use RuntimeException;

/**
 * @internal Native standalone Redis and Valkey atomic protocol.
 * @phpstan-import-type FencedReservation from ArrayCacheAdapter
 * @psalm-import-type FencedReservation from ArrayCacheAdapter
 */
trait RedisAtomicOperations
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
if current and (ARGV[4] == 'missing' or current ~= ARGV[1]) then
    return 0
end
if tonumber(ARGV[3]) > 0 then
    redis.call('SET', KEYS[1], ARGV[2], 'EX', tonumber(ARGV[3]))
else
    redis.call('SET', KEYS[1], ARGV[2])
end
return 1
LUA;

    private int $activeFences = 0;

    /**
     * @internal
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    public function atomicCompareAndDelete(string $key, mixed $expected): bool
    {
        $mapped = $this->map($key);
        $raw = AdapterValueNormalizer::nullableString(RedisValueGuard::read($this->redis, $mapped));
        if ($raw === null) {
            return false;
        }
        $record = $this->decodeStateRecord($raw, $key);
        if ($record === null || $record->namespaceGeneration !== null || $record->tags !== [] || $record->value !== $expected) {
            return false;
        }

        $deleted = RedisValueGuard::conditionalResult($this->evaluateScript(
            RedisValueGuard::DELETE_IF_UNCHANGED_SCRIPT,
            [$mapped, $raw],
            1,
        ));
        if ($deleted) {
            $this->discardDeferredKey($key);
        }

        return $deleted;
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
        $existing = AdapterValueNormalizer::nullableString(RedisValueGuard::read($this->redis, $mapped));
        if ($existing === null) {
            return false;
        }
        $record = $this->decodeRecordFromBlob($existing, $key);
        if (!$record instanceof CacheRecord || $record->namespaceGeneration !== null
            || $record->tags !== [] || $record->value !== $expected) {
            return false;
        }

        $blob = $this->encodeItem($replacement, $expiration['expiresAt']);

        return $this->replaceUnchanged($mapped, $existing, $blob, $ttl);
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
        if (!$record instanceof CacheRecord || $record->namespaceGeneration !== null
            || !$this->tagSnapshotIsCurrent($record->tags)) {
            return $this->genericMiss($key);
        }

        return $this->genericItemFromRecord($key, $record);
    }

    /**
     * @internal
     * @throws CacheInvalidArgumentException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function atomicGetAndSet(CacheItemInterface $item): CacheItemInterface
    {
        if (!$this->ownsItem($item)) {
            throw new CacheInvalidArgumentException('The cache item belongs to another pool.');
        }
        $key = $item->getKey();
        $mapped = $this->map($key);
        $deadline = CachePayloadCodec::expirationFromItem($item)['expiresAt'];
        $blob = $this->encodeItem($item, $deadline);

        for ($attempt = 0; $attempt < 4; ++$attempt) {
            $previous = $this->tryExchange($key, $mapped, $blob, $deadline);
            if ($previous !== null) {
                return $previous;
            }
        }

        throw new RuntimeException('The cache record changed repeatedly during atomic replacement.');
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

        $existing = AdapterValueNormalizer::nullableString(RedisValueGuard::read($this->redis, $key));
        if ($existing === null) {
            return RedisValueGuard::setNx($this->redis, $key, $blob, $options);
        }

        $record = $this->decodeRecordFromBlob($existing, $item->getKey());
        if ($record instanceof CacheRecord && $record->namespaceGeneration === null
            && $this->tagSnapshotIsCurrent($record->tags)) {
            return false;
        }

        return RedisValueGuard::conditionalResult($this->evaluateScript(
            self::REPLACE_STALE_SCRIPT,
            [$key, $existing, $blob, (string) ($ttl ?? 0)],
            1,
        ));
    }

    /**
     * @internal A valid standalone record with a namespace generation holds a resolver reservation.
     * @phpstan-param FencedReservation $reservation
     * @psalm-param FencedReservation $reservation
     * @throws CacheInvalidArgumentException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function publishFenced(CacheItem $item, array $reservation): void
    {
        $deadline = $item->expirationTimestamp();
        $blob = $this->encodeItem($item, $deadline);
        $ttl = $deadline === null ? null : CacheInput::relativeTtl($deadline, time());
        if ($ttl !== null && $ttl <= 0) {
            return;
        }

        $this->assertFencedOptions();
        $this->replaceFenced($this->map($item->getKey()), $reservation['owner'], $blob, $ttl ?? 0, 'EX', $reservation['tags']);
    }

    /**
     * @internal
     * @phpstan-param FencedReservation $reservation
     * @psalm-param FencedReservation $reservation
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    public function releaseFenced(string $key, array $reservation): void
    {
        try {
            $this->assertFencedOptions();
            RedisValueGuard::conditionalResult($this->evaluateScript(
                RedisValueGuard::DELETE_IF_UNCHANGED_SCRIPT,
                [$this->map($key), $reservation['owner']],
                1,
            ));
        } finally {
            --$this->activeFences;
        }
    }

    /**
     * @internal
     * @param list<string> $tags
     * @phpstan-return FencedReservation
     * @psalm-return FencedReservation
     * @throws CacheInvalidArgumentException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function reserveFenced(string $key, array $tags): array
    {
        $this->assertFencedOptions();
        $lease = $this->options()->rememberLockLeaseSeconds;
        $milliseconds = RedisValueGuard::leaseMilliseconds($lease);

        $mapped = $this->map($key);
        $previous = AdapterValueNormalizer::nullableString(RedisValueGuard::read($this->redis, $mapped));
        $record = $previous === null ? null : $this->decodeStateRecord($previous, $key);
        if ($record !== null && ($record->namespaceGeneration !== null || $this->tagSnapshotIsCurrent($record->tags))) {
            throw new CacheBackendException('A cache resolver cannot reserve publication for this key.');
        }
        if ($this->activeFences >= 128) {
            throw new CacheBackendException('The Redis cache reached its active resolver limit.');
        }

        $this->assertFencedOptions();
        $generations = $this->getTagGenerations($tags);
        $owner = $this->encodeItem($this->createItem($key), null, self::newGeneration());
        $published = $previous === null
            ? RedisValueGuard::setNx($this->redis, $mapped, $owner, ['nx', 'px' => $milliseconds])
            : $this->replaceFenced($mapped, $previous, $owner, $milliseconds, 'PX', []);
        if (!$published) {
            throw new CacheBackendException('A cache resolver cannot reserve publication for this key.');
        }
        ++$this->activeFences;

        return ['owner' => $owner, 'deadline' => microtime(true) + $lease, 'tags' => $generations];
    }

    /** @internal */
    public function supportsFencedResolution(): bool
    {
        return RedisValueGuard::usesImmediateRawCommands($this->redis);
    }

    /** @throws CacheInvalidArgumentException */
    private function assertFencedOptions(): void
    {
        if (!$this->supportsFencedResolution()) {
            throw new CacheInvalidArgumentException('Fenced Redis resolution requires an idle raw client with no additional key prefix.');
        }
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    private function consumeRequiredRecord(string $key): CacheItem
    {
        $mapped = $this->map($key);
        $raw = AdapterValueNormalizer::nullableString(RedisValueGuard::read($this->redis, $mapped));
        if ($raw === null) {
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

        return $record->namespaceGeneration === null
            ? $this->genericItemFromRecord($key, $record)
            : $this->genericMiss($key);
    }

    /**
     * @param array<int|string, string> $tags
     * @throws RuntimeException
     */
    private function replaceFenced(string $key, string $previous, string $blob, int $ttl, string $unit, array $tags): bool
    {
        $generations = [];
        foreach ($tags as $tag => $generation) {
            $generations[$this->mapTag((string) $tag)] = $generation;
        }

        return RedisValueGuard::conditionalResult($this->evaluateScript(
            RedisValueGuard::FENCED_REPLACE_SCRIPT,
            RedisValueGuard::fencedReplaceArguments($key, $previous, $blob, $ttl, $unit, $generations),
            count($generations) + 1,
        ));
    }

    /** @throws RuntimeException */
    private function replaceUnchanged(string $key, string $existing, string $blob, ?int $ttl): bool
    {
        return RedisValueGuard::conditionalResult($this->evaluateScript(
            self::COMPARE_AND_SET_SCRIPT,
            [$key, $existing, $blob, (string) ($ttl ?? 0)],
            1,
        ));
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    private function tryExchange(string $key, string $mapped, string $blob, ?int $deadline): ?CacheItem
    {
        $existing = AdapterValueNormalizer::nullableString(RedisValueGuard::read($this->redis, $mapped));
        $record = $existing !== null ? $this->decodeStateRecord($existing, $key) : null;
        if ($record !== null && $record->tags !== []) {
            throw new RuntimeException('Atomic replacement requires an untagged record.');
        }
        $ttl = $deadline === null ? null : CacheInput::relativeTtl($deadline, time());
        if ($ttl !== null && $ttl <= 0) {
            return $this->genericMiss($key);
        }

        $stored = $existing !== null
            ? $this->replaceUnchanged($mapped, $existing, $blob, $ttl)
            : RedisValueGuard::conditionalResult($this->evaluateScript(
                self::REPLACE_STALE_SCRIPT,
                [$mapped, '', $blob, (string) ($ttl ?? 0), 'missing'],
                1,
            ));
        if (!$stored) {
            return null;
        }
        $this->discardDeferredKey($key);

        return $record === null || $record->namespaceGeneration !== null
            ? $this->genericMiss($key)
            : $this->genericItemFromRecord($key, $record);
    }
}
