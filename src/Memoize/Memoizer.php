<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Memoize;

use Exception;
use Infocyph\Runwire\Exception\CancelledException;
use InvalidArgumentException;
use WeakMap;

final class Memoizer
{
    private const int CACHE_LIMIT = 2048;

    private static ?self $instance = null;

    private int $generation = 0;

    private int $hits = 0;

    private int $misses = 0;

    /** @var WeakMap<object, array<string, mixed>> */
    private WeakMap $objectCache;

    /** @var array<string, mixed> */
    private array $staticCache = [];

    private function __construct(
        private readonly int $maxEntries = self::CACHE_LIMIT,
        private readonly ?int $maxObjectBuckets = null,
        private readonly ?float $ttlSeconds = null,
        private readonly bool $cacheFailures = false,
    ) {
        $this->objectCache = new WeakMap();
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * Create independent memoization state without using the process singleton.
     * @throws InvalidArgumentException
     */
    public static function isolated(
        int $maxEntries = self::CACHE_LIMIT,
        ?int $maxObjectBuckets = null,
        ?float $ttlSeconds = null,
        bool $cacheFailures = false,
    ): self {
        if ($maxEntries < 1 || ($maxObjectBuckets !== null && $maxObjectBuckets < 1)) {
            throw new InvalidArgumentException('Memoization entry and object bucket limits must be positive.');
        }

        if ($ttlSeconds !== null && (!is_finite($ttlSeconds) || $ttlSeconds <= 0.0)) {
            throw new InvalidArgumentException('Memoization TTL must be finite and positive.');
        }

        if ($cacheFailures && $ttlSeconds === null) {
            throw new InvalidArgumentException('Caching memoized failures requires a finite TTL.');
        }

        return new self($maxEntries, $maxObjectBuckets, $ttlSeconds, $cacheFailures);
    }

    public function flush(): void
    {
        ++$this->generation;
        $this->staticCache = [];
        $this->objectCache = new WeakMap();
        $this->hits = $this->misses = 0;
    }

    /**
     * @param callable $callable The callable argument.
     * @param array $params The params argument.
     * @phpstan-param array<array-key, mixed> $params
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws Exception A memoized resolver failure when failure caching is enabled.
     */
    public function get(callable $callable, array $params = [], ?string $identity = null): mixed
    {
        $cacheKey = self::buildCacheKey(
            $identity === null ? CallableFingerprint::callable($callable) : self::explicitIdentity($identity),
            $params,
        );

        if ($this->ttlSeconds !== null) {
            return $this->getExpiring(null, $cacheKey, $callable, $params, $this->ttlSeconds);
        }

        if (array_key_exists($cacheKey, $this->staticCache)) {
            $this->hits++;

            return $this->staticCache[$cacheKey];
        }

        $this->misses++;
        $generation = $this->generation;
        $value = $callable(...$params);
        if ($this->generation === $generation && !array_key_exists($cacheKey, $this->staticCache)) {
            $this->store($this->staticCache, $cacheKey, $value);
        }

        return $value;
    }

    /**
     * @param object $object The object argument.
     * @param callable $callable The callable argument.
     * @param array $params The params argument.
     * @phpstan-param array<array-key, mixed> $params
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws Exception A memoized resolver failure when failure caching is enabled.
     */
    public function getFor(object $object, callable $callable, array $params = [], ?string $identity = null): mixed
    {
        $cacheKey = self::buildCacheKey(
            $identity === null ? CallableFingerprint::callable($callable) : self::explicitIdentity($identity),
            $params,
        );

        if ($this->ttlSeconds !== null) {
            return $this->getExpiring($object, $cacheKey, $callable, $params, $this->ttlSeconds);
        }

        $bucket = $this->objectCache[$object] ?? [];
        if (array_key_exists($cacheKey, $bucket)) {
            $this->hits++;

            return $bucket[$cacheKey];
        }

        unset($bucket);
        $this->misses++;
        $generation = $this->generation;
        $value = $callable(...$params);
        if ($this->generation !== $generation) {
            return $value;
        }

        $bucket = $this->objectCache[$object] ?? null;
        if ($bucket === null && $this->maxObjectBuckets !== null
            && count($this->objectCache) >= $this->maxObjectBuckets) {
            return $value;
        }

        $bucket ??= [];
        if (!array_key_exists($cacheKey, $bucket)) {
            $this->store($bucket, $cacheKey, $value);
            $this->objectCache[$object] = $bucket;
        }

        return $value;
    }

    /**
     * @phpstan-return array{hits:int,misses:int,total:int}
     */
    public function stats(): array
    {
        return [
            'hits' => $this->hits,
            'misses' => $this->misses,
            'total' => $this->hits + $this->misses,
        ];
    }

    /**
     * @param string $signature The signature argument.
     * @param array $params The params argument.
     * @phpstan-param array<array-key, mixed> $params
     * @throws \InvalidArgumentException
     */
    private static function buildCacheKey(string $signature, array $params): string
    {
        if ($params === []) {
            return $signature;
        }

        $normalized = [];
        foreach ($params as $key => $param) {
            $normalized[$key] = CallableFingerprint::value($param);
        }

        return $signature . '|' . hash('xxh128', serialize($normalized));
    }

    /** @throws InvalidArgumentException */
    private static function explicitIdentity(string $identity): string
    {
        $length = strlen($identity);
        if ($length < 1 || $length > 256) {
            throw new InvalidArgumentException('A memoization identity must contain 1-256 bytes.');
        }

        return 'explicit:' . $length . ':' . $identity;
    }

    /** @param array<string, mixed> $bucket */
    private function discardExpired(?object $owner, string $key, array $bucket): void
    {
        if ($owner === null) {
            unset($this->staticCache[$key]);

            return;
        }
        unset($bucket[$key]);
        if ($bucket === []) {
            unset($this->objectCache[$owner]);

            return;
        }
        $this->objectCache[$owner] = $bucket;
    }

    /**
     * @param array<array-key, mixed> $params
     * @throws Exception
     */
    private function getExpiring(
        ?object $owner,
        string $key,
        callable $callable,
        array $params,
        float $ttl,
    ): mixed {
        $bucket = $owner === null ? $this->staticCache : ($this->objectCache[$owner] ?? []);
        /** @var ExpiringMemoizedValue|null $current Configured TTL buckets contain expiring entries. */
        $current = $bucket[$key] ?? null;
        if ($current?->isLive()) {
            ++$this->hits;

            return $current->result();
        }
        if ($current !== null) {
            $this->discardExpired($owner, $key, $bucket);
        }
        unset($bucket, $current);

        ++$this->misses;
        $generation = $this->generation;

        try {
            $entry = new ExpiringMemoizedValue($callable(...$params), $ttl);
        } catch (Exception $failure) {
            if (!$this->cacheFailures || $failure instanceof CancelledException) {
                throw $failure;
            }
            $entry = new ExpiringMemoizedValue(null, $ttl, $failure);
        }
        if ($generation === $this->generation) {
            $this->publishExpiring($owner, $key, $entry);
        }

        return $entry->result();
    }

    private function publishExpiring(?object $owner, string $key, ExpiringMemoizedValue $entry): void
    {
        if ($owner === null) {
            $bucket = &$this->staticCache;
        } else {
            $bucket = $this->objectCache[$owner] ?? [];
        }
        /** @var ExpiringMemoizedValue|null $current Configured TTL buckets contain expiring entries. */
        $current = $bucket[$key] ?? null;
        if ($current?->isLive()) {
            return;
        }
        if ($owner !== null && !isset($this->objectCache[$owner])
            && $this->maxObjectBuckets !== null && count($this->objectCache) >= $this->maxObjectBuckets) {
            return;
        }

        unset($bucket[$key]);
        $this->store($bucket, $key, $entry);
        if ($owner !== null) {
            $this->objectCache[$owner] = $bucket;
        }
    }

    /**
     * @param array $cache The cache bucket.
     * @phpstan-param array<string, mixed> $cache
     */
    private function store(array &$cache, string $key, mixed $value): void
    {
        $cache[$key] = $value;
        if (count($cache) > $this->maxEntries) {
            unset($cache[array_key_first($cache)]);
        }
    }
}
