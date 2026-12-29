<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheInput;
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

    private string $dataDirectory;

    private string $lockDirectory;

    private string $metadataDirectory;

    /**
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    public function __construct(string $namespace = 'default', ?string $baseDir = null)
    {
        $this->createDirectory($namespace, $baseDir);
    }

    #[\Override]
    public function clear(): bool
    {
        $ok = $this->clearDirectoryFiles($this->dataDirectory, '.cache');
        $ok = $this->clearDirectoryFiles($this->metadataDirectory, '.generation') && $ok;
        $this->clearDeferred();

        return $ok;
    }

    /**
     * @param list<string> $tags
     * @throws RuntimeException
     */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        foreach ($tags as $tag) {
            $path = $this->metadataFileFor($tag);
            if (!$this->atomicReplace($path, self::newGeneration())) {
                return false;
            }
        }

        return true;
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

    /**
     * @throws CacheInvalidArgumentException
     * @throws RuntimeException
     */
    private function createDirectory(string $ns, ?string $baseDir): void
    {
        $baseDir = rtrim($baseDir ?? $this->defaultBaseDirectory(), DIRECTORY_SEPARATOR);
        $ns = CacheInput::namespace($ns);
        $root = $baseDir . DIRECTORY_SEPARATOR . 'cache_' . $ns;
        $this->dataDirectory = $root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR;
        $this->metadataDirectory = $root . DIRECTORY_SEPARATOR . 'meta' . DIRECTORY_SEPARATOR;
        $this->lockDirectory = $root . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR;

        $this->ensureBaseDirectoryExists($baseDir);
        $this->ensureCacheDirectoryExists($root);
        foreach ([$this->dataDirectory, $this->metadataDirectory, $this->lockDirectory] as $directory) {
            $this->ensureCacheDirectoryExists($directory);
        }
    }

    private function defaultBaseDirectory(): string
    {
        return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, self::DEFAULT_BASE_DIR);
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

    /**
     * @throws CacheInvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws RuntimeException
     */
    private function persistItemUnlocked(CacheItemInterface $item): bool
    {
        $expires = CachePayloadCodec::expirationFromItem($item);
        $ttl = $expires['ttl'];
        if ($ttl !== null && $ttl <= 0) {
            return $this->deleteItemUnlocked($item->getKey());
        }

        $blob = $this->encodeItem($item, $expires['expiresAt']);
        $tmp = tempnam($this->dataDirectory, 'c_');
        if ($tmp === false) {
            return false;
        }
        if (file_put_contents($tmp, $blob, LOCK_EX) === false) {
            if (is_file($tmp)) {
                unlink($tmp);
            }

            return false;
        }
        if (!rename($tmp, $this->fileFor($item->getKey()))) {
            if (is_file($tmp)) {
                unlink($tmp);
            }

            return false;
        }

        return true;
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
}
