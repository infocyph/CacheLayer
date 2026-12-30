<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cluster\Consumer;

use Infocyph\CacheLayer\Cluster\Cursor\CursorStoreInterface;
use Infocyph\CacheLayer\Cluster\Cursor\SqliteCursorStore;
use Infocyph\CacheLayer\Cluster\Event\InvalidationEvent;
use Infocyph\CacheLayer\Cluster\Exception\ClusterTransportException;
use Infocyph\CacheLayer\Cluster\Health\ClusterStatusTracker;
use Infocyph\CacheLayer\Cluster\Recovery\ClusterRecoveryManager;
use Infocyph\CacheLayer\Cluster\Transport\InvalidationTransportInterface;
use Throwable;

final readonly class InvalidationConsumer
{
    private const int MAX_COALESCED_IDENTIFIERS = 200;

    public function __construct(
        private InvalidationTransportInterface $transport,
        private CursorStoreInterface $cursorStore,
        private InvalidationHandler $handler,
        private ClusterRecoveryManager $recovery,
        private string $cluster,
        private string $nodeId,
        private ClusterStatusTracker $status,
        private bool $replayOriginEvents = false,
        private bool $coalesceInvalidations = false,
        private ?int $maxBatchKeys = null,
    ) {}

    /**
     * @throws Throwable
     */
    public function consume(int $limit = 1_000): int
    {
        if ($limit < 1) {
            return 0;
        }

        try {
            $recovered = $this->recovery->recoverIfRequired();
            $cursor = $this->cursorStore->current();
            $batch = $this->transport->consumeAfter($this->cluster, $cursor, $limit);
            $count = count($batch->events);
            if ($count > $limit) {
                throw new ClusterTransportException('Invalidation transport exceeded the requested batch limit.');
            }

            if ($this->coalesceInvalidations) {
                $this->consumeCoalesced($batch->events, $cursor);
            } else {
                foreach ($batch->events as $event) {
                    $id = $this->validateEvent($event, $cursor);
                    if ($this->shouldApply($event)) {
                        $this->handler->handle($event);
                    }
                    $this->advance($cursor, $id);
                    $cursor = $id;
                }
            }

            $this->status->recordConsume($count, $recovered);

            return $count;
        } catch (Throwable $exception) {
            $this->status->recordFailure($exception);

            throw $exception;
        }
    }

    /** @throws \Infocyph\CacheLayer\Cluster\Exception\ClusterCacheException */
    private function advance(?string $previous, string $next): void
    {
        if ($this->cursorStore instanceof SqliteCursorStore) {
            $this->cursorStore->replaceIfCurrent($previous, $next);
        } else {
            $this->cursorStore->advance($next);
        }
    }

    /**
     * @param list<string> $identifiers
     * @throws \Infocyph\CacheLayer\Cluster\Exception\ClusterCacheException
     */
    private function applyGroup(?string $cursor, string $last, ?InvalidationEvent $event, array $identifiers): void
    {
        if ($event !== null) {
            $this->handler->handleGroup($event, $identifiers);
        }
        $this->advance($cursor, $last);
    }

    /**
     * @param list<InvalidationEvent> $events
     * @throws \Infocyph\CacheLayer\Cluster\Exception\ClusterCacheException
     */
    private function consumeCoalesced(array $events, ?string $cursor): void
    {
        $last = $cursor;
        $group = null;
        $identifiers = [];
        $groupLimit = min(self::MAX_COALESCED_IDENTIFIERS, $this->maxBatchKeys ?? self::MAX_COALESCED_IDENTIFIERS);
        foreach ($events as $event) {
            $id = $this->validateEvent($event, $last);
            $next = $this->shouldApply($event) ? $event : null;
            if ($last !== null && $last !== $cursor
                && (count($identifiers) >= $groupLimit || $this->endsGroup($group, $next))) {
                $this->applyGroup($cursor, $last, $group, $identifiers);
                $cursor = $last;
                $identifiers = [];
            }
            $group = $next;
            if ($group?->identifier !== null) {
                $identifiers[] = $group->identifier;
            }
            $last = $id;
        }
        if ($last !== null && $last !== $cursor) {
            $this->applyGroup($cursor, $last, $group, $identifiers);
        }
    }

    private function endsGroup(?InvalidationEvent $current, ?InvalidationEvent $next): bool
    {
        return $current?->namespace !== $next?->namespace || $current?->type !== $next?->type;
    }

    private function shouldApply(InvalidationEvent $event): bool
    {
        return $event->originNodeId !== $this->nodeId || $this->replayOriginEvents
            || str_ends_with($event->originNodeId, InvalidationEvent::REPLAY_ORIGIN_SUFFIX);
    }

    /** @throws ClusterTransportException */
    private function validateEvent(InvalidationEvent $event, ?string $cursor): string
    {
        $id = $event->id;
        if ($id === null || $event->cluster !== $this->cluster) {
            throw new ClusterTransportException('Invalidation transport returned an event outside the requested cluster or without an ID.');
        }
        if ($cursor !== null && !$this->transport->isCursorBefore($cursor, $id)) {
            throw new ClusterTransportException('Invalidation transport returned a duplicate or out-of-order event.');
        }

        return $id;
    }
}
