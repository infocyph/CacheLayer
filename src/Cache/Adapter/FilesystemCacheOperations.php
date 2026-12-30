<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\CacheRecord;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Psr\Cache\CacheItemInterface;
use RuntimeException;

/** @internal Shared filesystem cache coordination and tag operations. */
trait FilesystemCacheOperations
{
    use SecuresFilesystemDirectories;

    private string $dataDirectory;

    private string $lockDirectory;

    private string $metadataDirectory;

    /**
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    public function __construct(string $namespace = 'default', ?string $baseDir = null)
    {
        $base = rtrim($baseDir ?? rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, self::DEFAULT_BASE_DIR), DIRECTORY_SEPARATOR);
        $root = $base . DIRECTORY_SEPARATOR . 'cache_' . CacheInput::namespace($namespace);
        $this->dataDirectory = $root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR;
        $this->metadataDirectory = $root . DIRECTORY_SEPARATOR . 'meta' . DIRECTORY_SEPARATOR;
        $this->lockDirectory = $root . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR;
        $this->prepareDirectories($base, $root);
    }

    /**
     * @throws RuntimeException
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function atomicCompareAndSet(string $key, mixed $expected, CacheItemInterface $replacement): bool
    {
        if (!$this->supportsItem($replacement)) {
            return false;
        }
        $expiration = CachePayloadCodec::expirationFromItem($replacement);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return false;
        }

        return $this->withKeyLock($key, function () use ($key, $expected, $replacement): bool {
            $record = $this->readLiveRecordUnlocked($key);
            if (!$record instanceof CacheRecord || $record->value !== $expected) {
                return false;
            }

            return $this->persistItemUnlocked($replacement);
        });
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function atomicGetAndDelete(string $key): CacheItemInterface
    {
        $this->discardDeferredKey($key);

        return $this->withKeyLock($key, function () use ($key): CacheItemInterface {
            $record = $this->readLiveRecordUnlocked($key);
            if (!$record instanceof CacheRecord) {
                return $this->genericMiss($key);
            }
            if (!$this->deleteItemUnlocked($key)) {
                throw new RuntimeException('Unable to delete consumed ' . self::FILE_TYPE . ' cache entry.');
            }

            return $this->genericItemFromRecord($key, $record);
        });
    }

    /**
     * @throws RuntimeException
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function atomicSetIfAbsent(CacheItemInterface $item): bool
    {
        if (!$this->supportsItem($item)) {
            return false;
        }
        $expiration = CachePayloadCodec::expirationFromItem($item);
        if ($expiration['ttl'] !== null && $expiration['ttl'] <= 0) {
            return false;
        }

        return $this->withKeyLock($item->getKey(), function () use ($item): bool {
            if ($this->readLiveRecordUnlocked($item->getKey()) instanceof CacheRecord) {
                return false;
            }

            return $this->persistItemUnlocked($item);
        });
    }

    /**
     * @throws RuntimeException
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function deleteItem(string $key): bool
    {
        $this->discardDeferredKey($key);

        return $this->withKeyLock($key, fn(): bool => $this->deleteItemUnlocked($key));
    }

    /**
     * @param array<array-key, string> $keys
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function deleteItems(array $keys): bool
    {
        $this->discardDeferredKeys($keys);

        $ok = true;
        foreach ($keys as $k) {
            $ok = $this->deleteItem($k) && $ok;
        }

        return $ok;
    }

    /**
     * @throws RuntimeException
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function getItem(string $key): CacheItem
    {
        $record = $this->readLiveRecordUnlocked($key);
        if ($record instanceof CacheRecord) {
            return $this->genericItemFromRecord($key, $record);
        }

        return $this->genericMiss($key);
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     * @throws RuntimeException
     */
    #[\Override]
    public function getTagGenerations(array $tags): array
    {
        $generations = [];
        foreach ($tags as $tag) {
            $path = $this->metadataFileFor($tag);
            $value = $this->readRegularCacheFile($path);
            if (!self::isGeneration($value)) {
                $value = self::newGeneration();
                if (!$this->atomicReplace($path, $value)) {
                    throw new RuntimeException('Unable to initialize ' . self::FILE_TYPE . ' tag generation.');
                }
            }
            $generations[$tag] = strtolower((string) $value);
        }

        return $generations;
    }

    /**
     * @param list<string> $tags
     * @throws RuntimeException
     */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        return array_all($tags, fn(string $tag): bool => $this->atomicReplace($this->metadataFileFor($tag), self::newGeneration()));
    }

    /**
     * @param array<string, CacheItemInterface> $items
     * @throws CacheInvalidArgumentException
     */
    #[\Override]
    public function saveItems(array $items): bool
    {
        if (!$this->supportsItems($items)) {
            return false;
        }

        $ok = true;
        foreach ($items as $item) {
            $ok = $this->persistItem($item) && $ok;
        }

        return $ok;
    }

    private function metadataFileFor(string $tag): string
    {
        return $this->metadataDirectory . hash('xxh128', $tag) . '.generation';
    }

    /**
     * @throws RuntimeException
     */
    private function persistItem(CacheItemInterface $item): bool
    {
        return $this->withKeyLock($item->getKey(), fn(): bool => $this->persistItemUnlocked($item));
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws RuntimeException
     */
    private function persistItemUnlocked(CacheItemInterface $item): bool
    {
        $expires = CachePayloadCodec::expirationFromItem($item);
        $key = $item->getKey();
        if ($expires['ttl'] !== null && $expires['ttl'] <= 0) {
            return $this->deleteItemUnlocked($key);
        }

        return $this->writeRecord($this->fileFor($key), $this->encodeItem($item, $expires['expiresAt']));
    }

    /** @throws RuntimeException */
    private function recordTagsAreCurrent(CacheRecord $record): bool
    {
        foreach ($record->tags as $tag => $generation) {
            $path = $this->metadataFileFor((string) $tag);
            $current = $this->readRegularCacheFile($path);
            if (!is_string($current) || strtolower($current) !== $generation) {
                return false;
            }
        }

        return true;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     * @throws RuntimeException
     */
    private function withKeyLock(string $key, callable $callback): mixed
    {
        $path = $this->lockDirectory . hash('xxh128', $key) . '.lock';
        $this->assertPathNotSymlink($path, self::KEY_LOCK_LABEL);
        $handle = fopen($path, 'c');
        if (!is_resource($handle) || !flock($handle, LOCK_EX)) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            throw new RuntimeException('Unable to acquire ' . self::FILE_TYPE . ' cache key lock.');
        }

        try {
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
