<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Psr\Cache\CacheItemInterface;

/** @internal Deferred queue shared by cache adapters. */
trait DeferredCacheWrites
{
    /** @var array<string, CacheItemInterface> */
    protected array $deferred = [];

    private bool $committing = false;

    private int $deferredEncodedBytes = 0;

    /** @throws CacheBackendException */
    #[\Override]
    public function commit(): bool
    {
        if ($this->committing) {
            return false;
        }
        if ($this->deferred === []) {
            return true;
        }

        $deferred = $this->deferred;
        $this->committing = true;

        try {
            $saved = $this->saveItems($this->deferredEncodedBytes === 0
                ? $deferred
                : array_map($this->decodeDeferredSnapshot(...), $deferred));
        } finally {
            $this->committing = false;
        }

        if ($saved && $this->deferred === $deferred) {
            $this->clearDeferred();
        } elseif ($saved) {
            foreach ($deferred as $key => $snapshot) {
                if (($this->deferred[$key] ?? null) === $snapshot) {
                    $this->removeDeferred($key);
                }
            }
        }

        return $saved;
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        if (!$this->ownsItem($item)) {
            return false;
        }
        $key = $this->deferredKey($item->getKey());
        if (!$this->canQueueDeferredKey($key)) {
            return false;
        }

        $snapshot = $this->deferredSnapshot($item);
        $budget = $this->options?->maxDeferredBytes;
        if ($budget !== null) {
            return $this->queueEncodedSnapshot($key, $snapshot, $budget);
        }
        $this->deferred[$key] = $snapshot;

        return true;
    }

    protected function clearDeferred(): void
    {
        $this->deferred = [];
        $this->deferredEncodedBytes = 0;
    }

    /**
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    protected function deferredRead(string $key): ?CacheItem
    {
        if ($this->deferred === []) {
            return null;
        }
        $pending = $this->deferred[$this->deferredKey($key)] ?? null;
        if (!$pending instanceof CacheItem) {
            return null;
        }
        if (!$pending->isHit()) {
            return new CacheItem($this, $key);
        }

        return $this->deferredEncodedBytes === 0 ? clone $pending : $this->decodeDeferredSnapshot($pending);
    }

    /**
     * @throws CacheInvalidArgumentException
     */
    protected function discardDeferredKey(string $key): void
    {
        CacheInput::key($key);
        if ($this->committing || $this->deferred === []) {
            return;
        }

        $this->removeDeferred($this->deferredKey($key));
    }

    /**
     * @param array<array-key, string> $keys
     * @throws CacheInvalidArgumentException
     */
    protected function discardDeferredKeys(array $keys): void
    {
        $keys = CacheInput::keys($keys);
        if ($this->committing || $this->deferred === []) {
            return;
        }

        foreach ($keys as $key) {
            $this->removeDeferred($this->deferredKey($key));
        }
    }

    protected function hasLiveDeferred(string $key): bool
    {
        $pending = $this->deferred[$this->deferredKey($key)] ?? null;

        return $pending instanceof CacheItem && $pending->isHit();
    }

    private function canQueueDeferredKey(string $key): bool
    {
        $limit = $this->options?->maxDeferredEntries;

        return $limit === null || count($this->deferred) < $limit || isset($this->deferred[$key]);
    }

    /**
     * @throws CacheBackendException
     * @throws CacheInvalidArgumentException
     */
    private function decodeDeferredSnapshot(CacheItemInterface $snapshot): CacheItem
    {
        $blob = AdapterValueNormalizer::nullableString($snapshot->get());
        $key = $snapshot->getKey();
        $record = $blob === null ? null : $this->payloadCodec()->decode($blob, $this->storageIdentity, $key);
        if ($record === null) {
            throw new CacheBackendException('The deferred cache snapshot was rejected.');
        }

        return new CacheItem($this, $key, $record->value, true, $record->expiresAt, $record->tags);
    }

    private function deferredKey(string $key): string
    {
        return "key:\0" . $key;
    }

    /**
     * @throws CacheInvalidArgumentException
     */
    private function deferredSnapshot(CacheItemInterface $item): CacheItem
    {
        $ttl = $item instanceof CacheItem ? $item->ttlSeconds() : null;
        $tags = $item instanceof CacheItem ? $item->getTagGenerations() : [];

        return new CacheItem($this, $item->getKey(), $item->get(), true)
            ->expiresAfter($ttl)
            ->setTagGenerations($tags);
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function queueEncodedSnapshot(string $key, CacheItem $snapshot, int $budget): bool
    {
        $blob = $this->encodeItem($snapshot, $snapshot->expirationTimestamp());
        $size = strlen($blob);
        $previous = strlen(AdapterValueNormalizer::nullableString(($this->deferred[$key] ?? null)?->get()) ?? '');
        $retained = $this->deferred === [] ? 0 : $this->deferredEncodedBytes - $previous;
        if ($size > $budget - $retained || !$this->canQueueDeferredKey($key)) {
            return false;
        }

        $this->deferred[$key] = new CacheItem($this, $snapshot->getKey(), $blob, true, $snapshot->expirationTimestamp());
        $this->deferredEncodedBytes = $retained + $size;

        return true;
    }

    private function removeDeferred(string $key): void
    {
        if ($this->deferredEncodedBytes !== 0) {
            $this->deferredEncodedBytes -= strlen(AdapterValueNormalizer::nullableString(($this->deferred[$key] ?? null)?->get()) ?? '');
        }
        unset($this->deferred[$key]);
    }
}
