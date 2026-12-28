<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cluster;

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cluster\Consumer\InvalidationConsumer;
use Infocyph\CacheLayer\Cluster\Consumer\InvalidationHandler;
use Infocyph\CacheLayer\Cluster\Coordinator\ClusterCoordinator;
use Infocyph\CacheLayer\Cluster\Cursor\CursorStoreInterface;
use Infocyph\CacheLayer\Cluster\Cursor\SqliteCursorStore;
use Infocyph\CacheLayer\Cluster\Event\InvalidationEvent;
use Infocyph\CacheLayer\Cluster\Exception\ClusterCacheException;
use Infocyph\CacheLayer\Cluster\Health\ClusterStatus;
use Infocyph\CacheLayer\Cluster\Health\ClusterStatusTracker;
use Infocyph\CacheLayer\Cluster\Outbox\ClusterOutbox;
use Infocyph\CacheLayer\Cluster\Recovery\ClusterRecoveryManager;
use Infocyph\CacheLayer\Cluster\Transport\InvalidationTransportInspectorInterface;
use Infocyph\CacheLayer\Cluster\Transport\InvalidationTransportInterface;
use Infocyph\CacheLayer\Cluster\Transport\TransactionalInvalidationTransportInterface;
use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration;
use PDO;

final readonly class ClusterRuntime
{
    public function __construct(
        private Cache $cache,
        private ClusterCoordinator $coordinator,
        private InvalidationConsumer $consumer,
        private ClusterRecoveryManager $recovery,
        private int $consumerBatchSize,
        private CursorStoreInterface $cursorStore,
        private InvalidationTransportInterface $transport,
        private ClusterStatusTracker $status,
        private string $cluster,
        private string $nodeId,
        private string $namespace,
        private ?int $maxInvalidationLagSeconds = null,
    ) {}

    public function cache(): Cache
    {
        return $this->cache;
    }

    public function cacheForRead(): ?Cache
    {
        if ($this->maxInvalidationLagSeconds === null) {
            return $this->cache;
        }

        try {
            if ($this->status->hasConsumeFailure() || $this->cursorStore->requiresRecovery()) {
                return null;
            }
            $cursor = $this->cursorStore->current();
            $oldest = $this->transport->oldestAvailableId($this->cluster);
            $newest = $this->transport->newestAvailableId($this->cluster);
            if ($cursor === null && $oldest === null && $newest === null) {
                return $this->cache;
            }
            if ($oldest === null || $newest === null || !$this->cursorInRetainedHistory($cursor, $oldest, $newest)) {
                return null;
            }

            if ($cursor === $newest) {
                return $this->cache;
            }

            // The retained history is ahead of the cursor, so an empty batch is inconclusive.
            $age = $this->oldestPendingAge($cursor, $oldest, 1);

            return $age !== null && $age <= $this->maxInvalidationLagSeconds ? $this->cache : null;
        } catch (ClusterCacheException) {
            return null;
        }
    }

    /**
     * @throws ClusterCacheException
     */
    public function clearNamespace(): void
    {
        $this->coordinator->clearNamespace();
    }

    /**
     * @throws \Throwable
     */
    public function consume(?int $limit = null): int
    {
        return $this->consumer->consume($limit ?? $this->consumerBatchSize);
    }

    /**
     * @throws ClusterCacheException
     * @throws \Throwable
     */
    public function drain(?int $limit = null, int $maxBatches = 100): int
    {
        $limit ??= $this->consumerBatchSize;
        if ($limit < 1 || $maxBatches < 1) {
            throw new ClusterCacheException('Cluster drain limit and maximum batches must be greater than zero.');
        }

        $total = 0;
        for ($batch = 0; $batch < $maxBatches; ++$batch) {
            $processed = $this->consumer->consume($limit);
            $total += $processed;
            if ($processed < $limit) {
                break;
            }
        }

        return $total;
    }

    /**
     * @throws ClusterCacheException
     */
    public function invalidateKey(string $key): void
    {
        $this->coordinator->invalidateKey($key);
    }

    /**
     * @throws ClusterCacheException
     */
    public function invalidateTag(string $tag): void
    {
        $this->coordinator->invalidateTag($tag);
    }

    /**
     * @param array $tags The tags argument.
     * @phpstan-param list<string> $tags
     * @throws ClusterCacheException
     */
    public function invalidateTags(array $tags): void
    {
        $this->coordinator->invalidateTags($tags);
    }

    /**
     * @throws ClusterCacheException
     */
    public function outbox(PDO $connection): ClusterOutbox
    {
        if (!$this->transport instanceof TransactionalInvalidationTransportInterface) {
            throw new ClusterCacheException('The configured Cluster Cache transport does not support transactional invalidation.');
        }

        return new ClusterOutbox(
            $connection,
            $this->transport,
            new InvalidationHandler($this->cache, $this->namespace),
            $this->cluster,
            $this->namespace,
            $this->nodeId,
        );
    }

    /**
     * @throws ClusterCacheException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function poll(
        ?int $limit = null,
        int $cycles = 1,
        float $idleSeconds = 0.1,
    ): int {
        $limit ??= $this->consumerBatchSize;
        if ($limit < 1 || $cycles < 1 || !is_finite($idleSeconds) || $idleSeconds < 0.0 || $idleSeconds > 60.0) {
            throw new ClusterCacheException('Cluster polling requires a positive limit/cycle count and a 0-60 second idle interval.');
        }

        $total = 0;
        for ($cycle = 0; $cycle < $cycles; ++$cycle) {
            RunwireIntegration::checkpoint();
            $processed = $this->consumer->consume($limit);
            $total += $processed;
            if ($cycle + 1 < $cycles && $processed < $limit && $idleSeconds > 0.0) {
                RunwireIntegration::sleep($idleSeconds);
            }
        }

        return $total;
    }

    /**
     * @throws ClusterCacheException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     */
    public function recoverIfRequired(): bool
    {
        $recovered = $this->recovery->recoverIfRequired();
        if ($recovered) {
            $this->status->recordRecovery();
        }

        return $recovered;
    }

    /**
     * @throws ClusterCacheException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     */
    public function skipEventAfterClear(string $eventId): void
    {
        ClusterInput::eventId($eventId);
        $cursor = $this->cursorStore instanceof SqliteCursorStore ? $this->cursorStore->current() : null;
        if (!$this->cache->clear()) {
            throw new ClusterCacheException('Unable to clear the local cache before skipping a cluster event.');
        }
        if ($this->cursorStore instanceof SqliteCursorStore) {
            $this->cursorStore->replaceIfCurrent($cursor, $eventId);
        } else {
            $this->cursorStore->advance($eventId);
        }
    }

    public function status(): ClusterStatus
    {
        $cursor = $this->cursorStore->current();
        $oldest = $this->transport->oldestAvailableId($this->cluster);
        $newest = null;
        $pending = null;
        if ($this->transport instanceof InvalidationTransportInspectorInterface) {
            $newest = $this->transport->newestAvailableId($this->cluster);
            $pending = $this->transport->countAfter($this->cluster, $cursor);
        }

        return $this->status->snapshot(
            $this->cluster,
            $this->nodeId,
            $cursor,
            $this->cursorStore->updatedAt(),
            $oldest,
            $newest,
            $pending,
            $this->oldestPendingAge($cursor, $oldest, $pending),
        );
    }

    private function cursorInRetainedHistory(?string $cursor, string $oldest, string $newest): bool
    {
        return !$this->transport->isCursorBefore($newest, $oldest)
            && ($cursor === null || (!$this->transport->isCursorBefore($cursor, $oldest)
                && !$this->transport->isCursorBefore($newest, $cursor)));
    }

    private function isPendingEvent(InvalidationEvent $event, ?string $cursor): bool
    {
        return $event->cluster === $this->cluster && $event->id !== null
            && ($cursor === null || $this->transport->isCursorBefore($cursor, $event->id));
    }

    private function oldestPendingAge(?string $cursor, ?string $oldest, ?int $pending): ?int
    {
        if ($pending === 0) {
            return 0;
        }
        if ($oldest === null) {
            return $pending === null ? 0 : null;
        }

        try {
            $event = $this->transport->consumeAfter($this->cluster, $cursor, 1)->events[0] ?? null;
            if ($event !== null && !$this->isPendingEvent($event, $cursor)) {
                return null;
            }
        } catch (ClusterCacheException) {
            return null;
        }
        if ($event === null) {
            return $pending === null ? 0 : null;
        }

        $now = time();

        return $event->createdAt <= $now ? $now - $event->createdAt : null;
    }
}
