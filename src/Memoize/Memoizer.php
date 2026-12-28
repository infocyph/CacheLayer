<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Memoize;

use InvalidArgumentException;
use ReflectionException;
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
    public static function isolated(int $maxEntries = self::CACHE_LIMIT, ?int $maxObjectBuckets = null): self
    {
        if ($maxEntries < 1 || ($maxObjectBuckets !== null && $maxObjectBuckets < 1)) {
            throw new InvalidArgumentException('Memoization entry and object bucket limits must be positive.');
        }

        return new self($maxEntries, $maxObjectBuckets);
    }

    public function flush(): void
    {
        ++$this->generation;
        $this->staticCache = [];
        $this->objectCache = new WeakMap();
        $this->hits = $this->misses = 0;
    }

    /**
     * @throws ReflectionException
     * @param callable $callable The callable argument.
     * @param array $params The params argument.
     * @phpstan-param array<array-key, mixed> $params
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function get(callable $callable, array $params = []): mixed
    {
        $cacheKey = self::buildCacheKey(
            CallableFingerprint::callable($callable),
            $params,
        );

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
     * @throws ReflectionException
     * @param object $object The object argument.
     * @param callable $callable The callable argument.
     * @param array $params The params argument.
     * @phpstan-param array<array-key, mixed> $params
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function getFor(object $object, callable $callable, array $params = []): mixed
    {
        $cacheKey = self::buildCacheKey(
            CallableFingerprint::callable($callable),
            $params,
        );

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
