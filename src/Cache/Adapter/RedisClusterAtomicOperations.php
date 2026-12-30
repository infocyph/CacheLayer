<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\CacheRecord;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Infocyph\CacheLayer\Support\RedisValueGuard;
use Psr\Cache\CacheItemInterface;
use RedisCluster;

/**
 * @internal Redis Cluster atomic protocol kept separate from normal cache mechanics.
 * @phpstan-import-type FencedReservation from ArrayCacheAdapter
 * @psalm-import-type FencedReservation from ArrayCacheAdapter
 */
trait RedisClusterAtomicOperations
{
    private const string ATOMIC_COMPARE_AND_SET_SCRIPT = <<<'LUA'
-- cachelayer:atomic-compare-and-set
local generation = redis.call('GET', KEYS[1])
if generation ~= ARGV[1] then
    return 0
end
local current = redis.call('GET', KEYS[2])
if not current or current ~= ARGV[2] then
    return 0
end
local ttl = tonumber(ARGV[4])
if ttl and ttl > 0 then
    redis.call('SET', KEYS[2], ARGV[3], 'EX', ttl)
else
    redis.call('SET', KEYS[2], ARGV[3])
end
return 1
LUA;

    private const string ATOMIC_GET_AND_DELETE_SCRIPT = <<<'LUA'
-- cachelayer:atomic-get-and-delete
local generation = redis.call('GET', KEYS[1])
local value = redis.call('GET', KEYS[2])
if not value then
    return {generation or false, false}
end
redis.call('DEL', KEYS[2])
return {generation or false, value}
LUA;

    private const string ATOMIC_SET_IF_ABSENT_SCRIPT = <<<'LUA'
-- cachelayer:atomic-set-if-absent
local generation = redis.call('GET', KEYS[1])
if generation ~= ARGV[1] then
    return -1
end
local current = redis.call('GET', KEYS[2])
if current then
    if ARGV[4] ~= '1' or current ~= ARGV[5] then
        return 0
    end
end
local ttl = tonumber(ARGV[3])
if ttl and ttl > 0 then
    redis.call('SET', KEYS[2], ARGV[2], 'EX', ttl)
else
    redis.call('SET', KEYS[2], ARGV[2])
end
return 1
LUA;

    private const int GENERATION_BYTES = 32;

    private const string RESOLVER_GENERATION_TAG = "\0resolver-generation";

    private int $activeFences = 0;

    /**
     * @internal
     * @param list<string> $tags
     * @throws CacheInvalidArgumentException
     */
    public function assertFencedTags(string $key, array $tags): void
    {
        $bucket = CacheInput::bucket($key, self::BUCKET_COUNT);
        foreach ($tags as $tag) {
            if (CacheInput::bucket($tag, self::BUCKET_COUNT) !== $bucket) {
                throw new CacheInvalidArgumentException('Fenced Redis Cluster tags must share the key bucket.');
            }
        }
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function atomicCompareAndSet(
        string $key,
        mixed $expected,
        CacheItemInterface $replacement,
    ): bool {
        $this->assertAtomicMode();
        if (!$this->supportsItem($replacement)) {
            return false;
        }
        $expiration = CachePayloadCodec::expirationFromItem($replacement);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return false;
        }

        $state = $this->atomicReadState($key);
        if (!is_string($state['existing'])) {
            return false;
        }
        $record = $this->decodeStateRecord($state['existing'], $key);
        if (!$record instanceof CacheRecord
            || $record->namespaceGeneration !== $state['generation']
            || $record->tags !== []
            || $record->value !== $expected) {
            return false;
        }

        $blob = $this->encodeItem($replacement, $expiration['expiresAt'], $state['generation']);
        $result = $this->evaluateScript(
            self::ATOMIC_COMPARE_AND_SET_SCRIPT,
            [
                $state['generationKey'],
                $state['dataKey'],
                $state['generation'],
                $state['existing'],
                $blob,
                (string) ($expiration['ttl'] ?? 0),
            ],
            2,
        );

        if (!in_array($result, [-1, 0, 1], true)) {
            throw new \RuntimeException('Redis Cluster atomic compare returned an invalid result.');
        }

        return $result === 1;
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \RuntimeException
     */
    public function atomicGetAndDelete(string $key): CacheItemInterface
    {
        $this->assertAtomicMode();
        $this->discardDeferredKey($key);

        if ($this->requiresValidRecords) {
            return $this->consumeVerified($key);
        }

        $bucket = CacheInput::bucket($key, self::BUCKET_COUNT);
        $result = $this->evaluateScript(
            self::ATOMIC_GET_AND_DELETE_SCRIPT,
            [$this->generationKey($bucket), $this->mapData($key)],
            2,
        );
        if (!is_array($result) || count($result) !== 2) {
            throw new \RuntimeException('Redis Cluster atomic consume returned an invalid result.');
        }

        $generation = self::normalizeGeneration($result[0] ?? null);
        $blob = $result[1] ?? null;
        if ($generation === null || !is_string($blob)) {
            return $this->genericMiss($key);
        }

        $record = $this->decodeRecordFromBlob($blob, $key);
        if (!$record instanceof CacheRecord
            || $record->namespaceGeneration !== $generation
            || !$this->tagSnapshotIsCurrent($record->tags)) {
            return $this->genericMiss($key);
        }

        return $this->genericItemFromRecord($key, $record);
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function atomicSetIfAbsent(CacheItemInterface $item): bool
    {
        $this->assertAtomicMode();
        if (!$this->supportsItem($item)) {
            return false;
        }
        $expiration = CachePayloadCodec::expirationFromItem($item);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return false;
        }

        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $result = $this->atomicSetIfAbsentAttempt($item, $expiration);
            if ($result !== -1) {
                return $result === 1;
            }
        }

        return false;
    }

    /**
     * @internal
     * @phpstan-param FencedReservation $reservation
     * @psalm-param FencedReservation $reservation
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function publishFenced(CacheItem $item, array $reservation): void
    {
        $generation = substr($reservation['owner'], 0, self::GENERATION_BYTES);
        $owner = substr($reservation['owner'], self::GENERATION_BYTES);
        $deadline = $item->expirationTimestamp();
        $blob = $this->encodeItem($item, $deadline, $generation);
        $ttl = $deadline === null ? null : CacheInput::relativeTtl($deadline, time());
        if ($ttl !== null && $ttl <= 0) {
            return;
        }

        $this->assertFencedOptions();
        $this->replaceFenced($item->getKey(), $owner, $blob, $ttl ?? 0, 'EX', $generation, $reservation['tags']);
    }

    /**
     * @internal
     * @phpstan-param FencedReservation $reservation
     * @psalm-param FencedReservation $reservation
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     */
    public function releaseFenced(string $key, array $reservation): void
    {
        try {
            $this->assertFencedOptions();
            RedisValueGuard::conditionalResult($this->evaluateScript(
                RedisValueGuard::DELETE_IF_UNCHANGED_SCRIPT,
                [$this->mapData($key), substr($reservation['owner'], self::GENERATION_BYTES)],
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
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function reserveFenced(string $key, array $tags): array
    {
        $this->assertFencedOptions();
        $this->assertFencedTags($key, $tags);
        if ($this->activeFences >= 128) {
            throw new CacheBackendException('The Redis Cluster cache reached its active resolver limit.');
        }
        $state = $this->atomicReadState($key);
        $previous = AdapterValueNormalizer::nullableString($state['existing']);
        $record = $previous === null ? null : $this->decodeStateRecord($previous, $key);
        $generation = $state['generation'];
        if ($record !== null && (($record->tags[self::RESOLVER_GENERATION_TAG] ?? null) === $generation
            || ($record->namespaceGeneration === $generation && $this->tagSnapshotIsCurrent($record->tags)))) {
            throw new CacheBackendException('A cache resolver cannot reserve publication for this key.');
        }

        $lease = $this->options()->rememberLockLeaseSeconds;
        $generations = $this->getTagGenerations($tags);
        $marker = new CacheItem($this, $key)->setTagGenerations([self::RESOLVER_GENERATION_TAG => $generation]);
        $owner = $this->encodeItem($marker, null, self::newGeneration());
        $this->assertFencedOptions();
        if (!$this->replaceFenced($key, $previous, $owner, RedisValueGuard::leaseMilliseconds($lease), 'PX', $generation, $generations)) {
            throw new CacheBackendException('A cache resolver cannot reserve publication for this key.');
        }
        ++$this->activeFences;

        return ['owner' => $generation . $owner, 'deadline' => microtime(true) + $lease, 'tags' => $generations];
    }

    /** @internal */
    public function supportsFencedResolution(): bool
    {
        return $this->cluster instanceof RedisCluster
            && RedisValueGuard::usesImmediateRawCommands($this->cluster)
            && $this->cluster->getOption(RedisCluster::OPT_SLAVE_FAILOVER) === RedisCluster::FAILOVER_NONE;
    }

    /** @throws \RuntimeException */
    private function assertAtomicMode(): void
    {
        if ($this->cluster instanceof RedisCluster) {
            RedisValueGuard::assertImmediateCommands($this->cluster);
        }
    }

    /** @throws CacheInvalidArgumentException */
    private function assertFencedOptions(): void
    {
        if (!$this->supportsFencedResolution()) {
            throw new CacheInvalidArgumentException('Fenced Redis Cluster resolution requires an idle raw client reading primaries.');
        }
    }

    /**
     * @return array{generationKey:string,dataKey:string,generation:string,existing:mixed}
     * @throws \RuntimeException
     */
    private function atomicReadState(string $key): array
    {
        $bucket = CacheInput::bucket($key, self::BUCKET_COUNT);
        $generationKey = $this->generationKey($bucket);
        $dataKey = $this->mapData($key);
        $values = $this->readBatch([$generationKey, $dataKey], atomic: true);

        return [
            'generationKey' => $generationKey,
            'dataKey' => $dataKey,
            'generation' => $this->namespaceGeneration($bucket, $values[0] ?? null),
            'existing' => $values[1] ?? null,
        ];
    }

    /**
     * @param array{ttl:int|null,expiresAt:int|null} $expiration
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function atomicSetIfAbsentAttempt(CacheItemInterface $item, array $expiration): int
    {
        $state = $this->atomicReadState($item->getKey());
        $replaceStale = false;
        $expectedExisting = '';
        if (is_string($state['existing'])) {
            $record = $this->decodeStateRecord($state['existing'], $item->getKey());
            if ($record instanceof CacheRecord
                && $record->namespaceGeneration === $state['generation']
                && $this->tagSnapshotIsCurrent($record->tags)) {
                return 0;
            }
            $replaceStale = true;
            $expectedExisting = $state['existing'];
        }

        $blob = $this->encodeItem($item, $expiration['expiresAt'], $state['generation']);
        $result = $this->evaluateScript(
            self::ATOMIC_SET_IF_ABSENT_SCRIPT,
            [
                $state['generationKey'],
                $state['dataKey'],
                $state['generation'],
                $blob,
                (string) ($expiration['ttl'] ?? 0),
                $replaceStale ? '1' : '0',
                $expectedExisting,
            ],
            2,
        );

        if ($result !== -1 && $result !== 0 && $result !== 1) {
            throw new \RuntimeException('Redis Cluster atomic insert returned an invalid result.');
        }

        return $result;
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \RuntimeException
     */
    private function consumeVerified(string $key): CacheItem
    {
        $state = $this->atomicReadState($key);
        $blob = AdapterValueNormalizer::nullableString($state['existing']);
        if ($blob === null) {
            return $this->genericMiss($key);
        }
        $record = $this->decodeStateRecord($blob, $key);
        if ($record === null) {
            return $this->genericMiss($key);
        }

        $generation = $state['generation'];
        $tags = $record->tags;
        $reserved = ($tags[self::RESOLVER_GENERATION_TAG] ?? null) === $generation;
        if (!$reserved && $record->namespaceGeneration !== $generation) {
            return $this->genericMiss($key);
        }

        $deleted = RedisValueGuard::conditionalDeletionResult($this->evaluateScript(
            RedisValueGuard::DELETE_IF_UNCHANGED_SCRIPT,
            [$state['dataKey'], $state['generationKey'], $blob, $state['generation']],
            2,
        ));
        if ($deleted === false) {
            throw new \RuntimeException('The Redis Cluster cache record changed during atomic consumption.');
        }

        return $deleted === true && !$reserved && $this->tagSnapshotIsCurrent($tags)
            ? $this->genericItemFromRecord($key, $record)
            : $this->genericMiss($key);
    }

    /**
     * @param array<int|string, string> $tags
     * @throws \RuntimeException
     */
    private function replaceFenced(string $key, ?string $previous, string $blob, int $ttl, string $unit, string $generation, array $tags): bool
    {
        $bucket = CacheInput::bucket($key, self::BUCKET_COUNT);
        $prefix = $this->prefix($bucket);
        $generations = [$this->generationKey($bucket) => $generation];
        foreach ($tags as $tag => $stamp) {
            $generations[$prefix . ':m:tag:' . $tag] = $stamp;
        }

        return RedisValueGuard::conditionalResult($this->evaluateScript(
            RedisValueGuard::FENCED_REPLACE_SCRIPT,
            RedisValueGuard::fencedReplaceArguments($prefix . ':d:' . $key, $previous, $blob, $ttl, $unit, $generations),
            count($generations) + 1,
        ));
    }
}
