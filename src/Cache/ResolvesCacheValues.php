<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache;

use Closure;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Cache\Lock\LockHandle;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Infocyph\CacheLayer\Node\Adapter\NodeCacheAdapter;
use Infocyph\CacheLayer\Node\Adapter\NodeSqliteCacheAdapter;
use Infocyph\Runwire\Exception\CancelledException;
use Psr\Cache\CacheItemInterface;
use Throwable;

/** @internal */
trait ResolvesCacheValues
{
    /**
     * @param callable(): mixed $resolver
     * @throws CacheInvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws CacheBackendException
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    #[\Override]
    public function remember(
        string $key,
        callable $resolver,
        mixed $ttl = null,
        array $tags = [],
    ): mixed {
        CacheInput::key($key);
        $tags = CacheInput::tags($tags);
        $ttl = CacheInput::ttl($ttl);

        return $this->rememberItem($key, $this->getItem($key), $resolver, $ttl, $tags);
    }

    /**
     * Resolve a miss with publication fenced by mutations in the same cache authority.
     *
     * @template T
     * @param callable(): T $resolver
     * @param array<mixed> $tags
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws Throwable
     */
    public function rememberFenced(
        string $key,
        callable $resolver,
        mixed $ttl = null,
        array $tags = [],
    ): mixed {
        $authority = $this->adapter instanceof NodeCacheAdapter ? $this->adapter->fencedAuthority() : $this->adapter;
        if (!$authority instanceof NodeSqliteCacheAdapter
            && !(($authority instanceof Adapter\RedisCacheAdapter || $authority instanceof Adapter\RedisClusterCacheAdapter)
                && $authority->supportsFencedResolution())
            && !($authority instanceof Adapter\ArrayCacheAdapter && $authority->supportsAtomicCache())) {
            throw new CacheInvalidArgumentException('Fenced resolution requires a supported array, Node SQLite, Redis, Valkey or Redis Cluster authority.');
        }
        CacheInput::key($key);
        $ttl = CacheInput::ttl($ttl);
        $tags = CacheInput::tags($tags);
        if ($authority instanceof Adapter\RedisClusterCacheAdapter) {
            $authority->assertFencedTags($key, $tags);
        }
        $item = $this->getItem($key);

        if ($item->isHit()) {
            return $item->get();
        }

        $reservation = $authority->reserveFenced($key, $tags);

        try {
            $value = $this->invokeResolver($resolver);
            if ($ttl === null || $ttl > 0) {
                $ttlSeconds = CacheInput::jitteredTtl($ttl, $this->options->rememberTtlJitterPercent);
                $record = new CacheItem($authority, $key)->set($value)
                    ->setTagGenerations($reservation['tags'])->expiresAfter($ttlSeconds);
                $authority->publishFenced($record, $reservation);
            }

            return $value;
        } finally {
            $authority->releaseFenced($key, $reservation);
        }
    }

    /**
     * @param callable(): mixed $resolver
     * @param array<mixed> $tags
     * @param (callable(string, Closure(): void): bool)|null $scheduleRefresh
     * @param (callable(Throwable): bool)|null $allowStaleOn
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws CacheBackendException
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \Random\RandomException
     * @throws Throwable Resolver or scheduler failure
     */
    public function rememberFresh(
        string $key,
        callable $resolver,
        FreshnessPolicy $policy,
        array $tags = [],
        ?callable $scheduleRefresh = null,
        ?callable $allowStaleOn = null,
    ): mixed {
        $tags = CacheInput::tags($tags);
        $item = $this->getItem($key);
        $refreshExpiration = null;
        if ($item instanceof CacheItem && $item->isHit()
            && ($policy->needsRefresh($item) || $policy->shouldRefreshEarly($item))) {
            $refreshExpiration = $item->expirationTimestamp();
            if ($scheduleRefresh !== null) {
                $accepted = $scheduleRefresh($key, function () use ($key, $resolver, $policy, $tags, $refreshExpiration): void {
                    $this->rememberItem(
                        $key,
                        $this->getItem($key),
                        $resolver,
                        $policy->hardTtl,
                        $tags,
                        $policy,
                        $refreshExpiration,
                        refreshOnly: true,
                    );
                });
                if ($accepted && $refreshExpiration !== null && $refreshExpiration > time()) {
                    return $item->get();
                }
            }
        }

        return $allowStaleOn === null
            ? $this->rememberItem($key, $item, $resolver, $policy->hardTtl, $tags, $policy, $refreshExpiration)
            : $this->rememberAllowingStale($key, $item, $resolver, $policy, $tags, $refreshExpiration, $allowStaleOn);
    }

    /**
     * @param array<array-key, string> $keys
     * @param callable(string): mixed $resolver
     * @param array<mixed> $tags
     * @return iterable<string, mixed>
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws CacheBackendException
     */
    public function rememberMultiple(array $keys, callable $resolver, mixed $ttl = null, array $tags = []): iterable
    {
        CacheInput::limitKeys($keys, 1_000);
        $ttl = CacheInput::ttl($ttl);
        $tags = CacheInput::tags($tags);

        return CacheBatchResults::remember(
            $this->getItems($keys),
            fn(string $key, CacheItemInterface $item): mixed => $this->rememberItem(
                $key,
                $item,
                static fn(): mixed => $resolver($key),
                $ttl,
                $tags,
            ),
        );
    }

    /**
     * @template T
     * @param callable(): T $resolver
     * @return T
     */
    private function invokeResolver(callable $resolver, ?FreshnessPolicy $policy = null): mixed
    {
        $detailed = $this->options->detailedMetrics && $this->metrics !== null;
        if (!$detailed && $policy?->adaptive !== true) {
            return $resolver();
        }

        $started = hrtime(true);
        $resolved = false;

        try {
            $value = $resolver();
            $resolved = true;
        } finally {
            $elapsed = hrtime(true) - $started;
            if ($detailed) {
                $this->metricDuration('resolver', $elapsed);
                $this->metric('resolver_exceptions', (int) !$resolved);
            }
        }

        if ($policy?->adaptive === true) {
            $policy->observeResolution($elapsed / 1_000_000_000);
        }

        return $value;
    }

    /**
     * @param callable(): mixed $resolver
     * @param list<string> $tags
     * @param callable(Throwable): bool $allowStaleOn
     * @throws Throwable
     */
    private function rememberAllowingStale(
        string $key,
        CacheItemInterface $item,
        callable $resolver,
        FreshnessPolicy $policy,
        array $tags,
        ?int $refreshExpiration,
        callable $allowStaleOn,
    ): mixed {
        $observed = new class {
            public ?Throwable $failure = null;
        };
        $trackedResolver = static function () use ($resolver, $observed): mixed {
            try {
                return $resolver();
            } catch (Throwable $failure) {
                $observed->failure = $failure;

                throw $failure;
            }
        };

        try {
            return $this->rememberItem($key, $item, $trackedResolver, $policy->hardTtl, $tags, $policy, $refreshExpiration);
        } catch (Throwable $failure) {
            if ($failure !== $observed->failure || $failure instanceof CancelledException || !$item->isHit() || !$allowStaleOn($failure)) {
                throw $failure;
            }
        }

        try {
            $fallback = $this->getItem($key);
        } catch (CacheBackendException) {
            throw $failure;
        }
        if (!$fallback->isHit()) {
            throw $failure;
        }

        return $fallback->get();
    }

    /**
     * @param callable(): mixed $resolver
     * @param list<string> $tags
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws CacheBackendException
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    private function rememberItem(
        string $key,
        CacheItemInterface $item,
        callable $resolver,
        ?int $ttl,
        array $tags,
        ?FreshnessPolicy $policy = null,
        ?int $refreshExpiration = null,
        bool $refreshOnly = false,
    ): mixed {
        if ($item->isHit() && ($policy === null || !$policy->needsRefresh($item, $refreshExpiration))) {
            $this->metric('remember_hit');

            return $item->get();
        }
        $this->metric('remember_miss');

        $lock = $this->backend(
            fn() => $this->lockProvider->acquire(
                $this->stampedeLockKey($key),
                $this->options->rememberLockWaitSeconds,
                $this->options->rememberLockLeaseSeconds,
            ),
            null,
            'lock_acquire',
        );
        $this->metric($lock === null ? 'lock_timeout' : 'lock_acquired');

        try {
            $item = $this->getItem($key);
            if ($item->isHit() && ($policy === null || !$policy->needsRefresh($item, $refreshExpiration))) {
                $this->metric('remember_hit');
                $this->metric('remember_hit_after_lock_wait', (int) $this->options->detailedMetrics);

                return $item->get();
            }

            if ($refreshOnly && ($lock === null || !$item->isHit())) {
                return null;
            }

            return $this->resolveRemembered($key, $resolver, $ttl, $tags, $lock, $policy);
        } finally {
            if ($lock !== null) {
                $this->backend(function () use ($lock): bool {
                    $this->lockProvider->release($lock);

                    return true;
                }, false, 'lock_release');
            }
        }
    }

    /**
     * @template T
     * @param callable(): T $resolver
     * @param list<string> $tags
     * @return T
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws CacheBackendException
     */
    private function resolveRemembered(
        string $key,
        callable $resolver,
        ?int $ttl,
        array $tags,
        ?LockHandle $lock,
        ?FreshnessPolicy $policy,
    ): mixed {
        $generations = $this->captureTagGenerations($tags);
        if ($lock === null) {
            $this->metric('remember_unlocked_compute');
        }
        $value = $this->invokeResolver($resolver, $policy);
        if ($lock !== null && !$this->backend(
            fn(): bool => $this->lockProvider->refresh($lock, $this->options->rememberLockLeaseSeconds),
            false,
            'lock_refresh',
        )) {
            $this->metric('lock_refresh_failure');
            $this->metric('remember_discarded_after_lock_loss');

            return $value;
        }
        $this->storeRemembered($key, $value, $policy?->resultTtl($value) ?? $ttl, $generations, $tags !== [], $policy === null);

        return $value;
    }

    private function stampedeLockKey(string $key): string
    {
        return 'cachelayer:remember:' . hash('xxh128', $this->namespace . "\0" . $key);
    }

    /**
     * @param array<int|string, string>|null $generations
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws CacheBackendException
     */
    private function storeRemembered(
        string $key,
        mixed $value,
        ?int $ttl,
        ?array $generations,
        bool $tagged,
        bool $jitter,
    ): void {
        if ($generations === null || !$this->tagGenerationsUnchanged($generations)) {
            if ($tagged) {
                $this->metric('remember_discarded_after_tag_change');
            }

            return;
        }
        if ($ttl !== null && $ttl <= 0) {
            $this->delete($key);

            return;
        }
        $ttlSeconds = $jitter ? CacheInput::jitteredTtl($ttl, $this->options->rememberTtlJitterPercent) : $ttl;
        if ($generations === []) {
            $this->set($key, $value, $ttlSeconds);

            return;
        }
        $this->setTaggedWithGenerations($key, $value, $generations, $ttlSeconds);
    }
}
