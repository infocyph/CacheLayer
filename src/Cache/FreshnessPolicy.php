<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache;

use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Psr\Cache\CacheItemInterface;

final class FreshnessPolicy
{
    private ?float $resolveSeconds = null;

    /** @throws CacheInvalidArgumentException */
    public function __construct(
        public readonly int $freshTtl,
        public readonly int $hardTtl,
        public readonly ?int $negativeTtl = null,
        public readonly int $earlyRefreshSeconds = 0,
        public readonly bool $adaptive = false,
    ) {
        if ($freshTtl < 0 || $hardTtl <= $freshTtl) {
            throw new CacheInvalidArgumentException('Freshness requires 0 <= fresh TTL < hard TTL.');
        }
        if ($negativeTtl !== null && ($negativeTtl < 0 || $negativeTtl > $hardTtl)) {
            throw new CacheInvalidArgumentException('Negative TTL must be between zero and the hard TTL.');
        }
        if ($earlyRefreshSeconds < 0 || $earlyRefreshSeconds > $freshTtl || ($adaptive && $earlyRefreshSeconds === 0)) {
            throw new CacheInvalidArgumentException('Early refresh must fit the fresh TTL and be enabled for adaptive refresh.');
        }
        CacheInput::expiryTimestamp($hardTtl, time());
    }

    /** @internal */
    public function earlyRefreshProbability(int $remainingFreshSeconds): float
    {
        if ($remainingFreshSeconds <= 0 || $remainingFreshSeconds >= $this->earlyRefreshSeconds) {
            return 0.0;
        }
        $scale = $this->resolveSeconds ?? (float) $this->earlyRefreshSeconds;

        return exp(-(float) $remainingFreshSeconds / $scale);
    }

    /**
     * @internal
     * @throws CacheInvalidArgumentException
     */
    public function needsRefresh(CacheItemInterface $item, ?int $forceExpiration = null): bool
    {
        if (!$item instanceof CacheItem) {
            return false;
        }
        $remainingFresh = $this->remainingFreshSeconds($item);

        return $remainingFresh !== null && ($remainingFresh <= 0 || $item->expirationTimestamp() === $forceExpiration);
    }

    /** @internal */
    public function observeResolution(float $seconds): void
    {
        $sample = min((float) $this->earlyRefreshSeconds, max(0.001, $seconds));
        $this->resolveSeconds = $this->resolveSeconds === null ? $sample : 0.75 * $this->resolveSeconds + 0.25 * $sample;
    }

    /** @internal */
    public function resultTtl(mixed $value): int
    {
        return $value === null ? $this->negativeTtl ?? $this->hardTtl : $this->hardTtl;
    }

    /**
     * @internal
     * @throws CacheInvalidArgumentException
     * @throws \Random\RandomException
     */
    public function shouldRefreshEarly(CacheItem $item): bool
    {
        $remainingFresh = $this->remainingFreshSeconds($item);
        $probability = $remainingFresh === null ? 0.0 : $this->earlyRefreshProbability($remainingFresh);

        return $probability > 0.0 && random_int(0, 999_999) < 1_000_000.0 * $probability;
    }

    /** @throws CacheInvalidArgumentException */
    private function remainingFreshSeconds(CacheItem $item): ?int
    {
        if ($this->negativeTtl !== null && $item->get() === null) {
            return null;
        }
        $ttl = $item->ttlSeconds();

        return $ttl === null ? null : max(0, $ttl) - ($this->hardTtl - $this->freshTtl);
    }
}
