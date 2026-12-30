<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cluster\Recovery;

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cluster\Cursor\CursorStoreInterface;
use Infocyph\CacheLayer\Cluster\Cursor\SqliteCursorStore;
use Infocyph\CacheLayer\Cluster\Exception\ClusterCacheException;
use Infocyph\CacheLayer\Cluster\Transport\InvalidationTransportInterface;

final readonly class ClusterRecoveryManager
{
    public function __construct(
        private Cache $cache,
        private CursorStoreInterface $cursorStore,
        private InvalidationTransportInterface $transport,
        private string $cluster,
    ) {}

    /**
     * @throws ClusterCacheException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     */
    public function recoverIfRequired(): bool
    {
        if ($this->cursorStore->requiresRecovery()) {
            $this->clearLocalCache();
            if ($this->cursorStore instanceof SqliteCursorStore) {
                return $this->cursorStore->initializeIfMissing();
            }
            $this->cursorStore->reset(null);

            return true;
        }

        $cursor = $this->cursorStore->current();
        if ($cursor === null) {
            return false;
        }

        $oldest = $this->transport->oldestAvailableId($this->cluster);
        if ($oldest === null) {
            return $this->clearAndReset($cursor, null);
        }

        if ($this->transport->isCursorBefore($cursor, $oldest)) {
            return $this->clearAndReset($cursor, $oldest);
        }

        $newest = $this->transport->newestAvailableId($this->cluster);
        if ($newest !== null && $this->transport->isCursorBefore($newest, $cursor)) {
            return $this->clearAndReset($cursor, null);
        }

        return false;
    }

    /**
     * @throws ClusterCacheException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     */
    private function clearAndReset(string $cursor, ?string $newCursor): true
    {
        $this->clearLocalCache();
        if ($this->cursorStore instanceof SqliteCursorStore) {
            $this->cursorStore->replaceIfCurrent($cursor, $newCursor);
        } else {
            $this->cursorStore->reset($newCursor);
        }

        return true;
    }

    /**
     * @throws ClusterCacheException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
     */
    private function clearLocalCache(): void
    {
        if (!$this->cache->clear()) {
            throw new ClusterCacheException('Unable to clear the local cache during cluster recovery.');
        }
    }
}
