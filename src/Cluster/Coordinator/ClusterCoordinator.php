<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cluster\Coordinator;

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cluster\Event\InvalidationEvent;
use Infocyph\CacheLayer\Cluster\Exception\ClusterCacheException;
use Infocyph\CacheLayer\Cluster\Transport\InvalidationTransportInterface;

final readonly class ClusterCoordinator
{
    private string $eventOrigin;

    public function __construct(
        private Cache $cache,
        private string $cluster,
        private string $namespace,
        string $nodeId,
        private InvalidationTransportInterface $transport,
        private bool $invalidateLocallyFirst = true,
    ) {
        $this->eventOrigin = $invalidateLocallyFirst ? $nodeId : InvalidationEvent::replayableOrigin($nodeId);
    }

    /**
     * @throws ClusterCacheException
     */
    public function clearNamespace(): void
    {
        $event = InvalidationEvent::namespace($this->cluster, $this->namespace, $this->eventOrigin);
        $this->coordinate($event, fn(): bool => $this->cache->clear());
    }

    /**
     * @throws ClusterCacheException
     */
    public function invalidateKey(string $key): void
    {
        $event = InvalidationEvent::key($this->cluster, $this->namespace, $key, $this->eventOrigin);
        $this->coordinate($event, fn(): bool => $this->cache->delete($key));
    }

    /**
     * @throws ClusterCacheException
     */
    public function invalidateTag(string $tag): void
    {
        $event = InvalidationEvent::tag($this->cluster, $this->namespace, $tag, $this->eventOrigin);
        $this->coordinate($event, fn(): bool => $this->cache->invalidateTag($tag));
    }

    /**
     * @param array $tags The tags argument.
     * @phpstan-param list<string> $tags
     * @throws ClusterCacheException
     */
    public function invalidateTags(array $tags): void
    {
        $seen = [];
        foreach ($tags as $tag) {
            if (isset($seen[$tag])) {
                continue;
            }

            $seen[$tag] = true;
            $this->invalidateTag($tag);
        }
    }

    /**
     * @throws ClusterCacheException
     */
    private function coordinate(InvalidationEvent $event, callable $invalidate): void
    {
        if ($this->invalidateLocallyFirst) {
            $this->invalidate($invalidate);
            $this->transport->publish($event);

            return;
        }

        $this->transport->publish($event);
        $this->invalidate($invalidate);
    }

    /**
     * @throws ClusterCacheException
     */
    private function invalidate(callable $invalidate): void
    {
        if (!$invalidate()) {
            throw new ClusterCacheException('Unable to invalidate the local node cache.');
        }
    }
}
