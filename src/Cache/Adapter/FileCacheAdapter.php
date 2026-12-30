<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheRecord;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Psr\Cache\CacheItemInterface;
use RuntimeException;

class FileCacheAdapter extends AbstractCacheAdapter implements AtomicCachePoolInterface
{
    use FilesystemCacheOperations;

    private const string DEFAULT_BASE_DIR = 'cachelayer/files';

    private const string FILE_TYPE = 'file';

    private const string KEY_LOCK_LABEL = 'File cache key lock';

    #[\Override]
    public function clear(): bool
    {
        $ok = $this->clearDirectoryFiles($this->dataDirectory, '.cache');
        $ok = $this->clearDirectoryFiles($this->metadataDirectory, '.generation') && $ok;
        $this->clearDeferred();

        return $ok;
    }

    /**
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        if (!$this->supportsItem($item)) {
            throw new CacheInvalidArgumentException('Invalid item type for FileCacheAdapter');
        }

        return $this->persistItem($item);
    }

    private function deleteItemUnlocked(string $key): bool
    {
        $file = $this->fileFor($key);

        return $this->deleteFile($file);
    }

    /**
     * @throws RuntimeException
     */
    private function ensureBaseDirectoryExists(string $baseDir): void
    {
        $this->assertPathNotSymlink($baseDir, 'Cache base directory');
        if (file_exists($baseDir) && !is_dir($baseDir)) {
            throw new RuntimeException('Cache base path ' . $baseDir . ' exists and is *not* a directory');
        }
        if (!is_dir($baseDir) && !mkdir($baseDir, 0700, true) && !is_dir($baseDir)) {
            $this->throwCreationError('Failed to create base directory ' . $baseDir);
        }
        $this->assertSecureDirectory($baseDir, 'Cache base directory');
    }

    /**
     * @throws RuntimeException
     */
    private function ensureCacheDirectoryExists(string $cacheDir): void
    {
        $this->assertPathNotSymlink($cacheDir, 'Cache directory');
        if (file_exists($cacheDir) && !is_dir($cacheDir)) {
            throw new RuntimeException($cacheDir . ' exists and is not a directory');
        }
        if (!is_dir($cacheDir) && !mkdir($cacheDir, 0700, true) && !is_dir($cacheDir)) {
            $this->throwCreationError('Failed to create cache directory ' . $cacheDir);
        }
        $this->assertSecureDirectory($cacheDir, 'Cache directory');
    }

    private function fileFor(string $key): string
    {
        return $this->dataDirectory . hash('xxh128', $key) . '.cache';
    }

    /** @throws RuntimeException */
    private function prepareDirectories(string $baseDir, string $root): void
    {
        $this->ensureBaseDirectoryExists($baseDir);
        $this->ensureCacheDirectoryExists($root);
        foreach ([$this->dataDirectory, $this->metadataDirectory, $this->lockDirectory] as $directory) {
            $this->ensureCacheDirectoryExists($directory);
        }
    }

    /** @throws RuntimeException */
    private function readLiveRecordUnlocked(string $key): ?CacheRecord
    {
        $file = $this->fileFor($key);
        $raw = $this->readRegularCacheFile($file);
        if ($raw === false) {
            return null;
        }

        $record = $this->requiresValidRecords ? $this->decodeStateRecord($raw, $key) : $this->decodeRecordFromBlob($raw, $key);
        if (!$record instanceof CacheRecord || !$this->recordTagsAreCurrent($record)) {
            return null;
        }

        return $record;
    }

    /**
     * @throws RuntimeException
     */
    private function throwCreationError(string $prefix): void
    {
        $err = error_get_last()['message'] ?? 'unknown error';

        throw new RuntimeException($prefix . ": $err");
    }

    /** @throws RuntimeException */
    private function writeRecord(string $file, string $blob): bool
    {
        return $this->writeThenReplace($file, $blob);
    }
}
