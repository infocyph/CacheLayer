<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheRecord;
use Psr\Cache\CacheItemInterface;
use RuntimeException;

final class PhpFilesCacheAdapter extends AbstractCacheAdapter implements AtomicCachePoolInterface
{
    use FilesystemCacheOperations;

    private const string DEFAULT_BASE_DIR = 'cachelayer/phpfiles';

    private const string FILE_TYPE = 'PHP-file';

    private const string KEY_LOCK_LABEL = 'PHP-file cache key lock';

    #[\Override]
    public function clear(): bool
    {
        $ok = $this->clearDirectoryFiles($this->dataDirectory, '.php', $this->invalidateOpcache(...));
        $ok = $this->clearDirectoryFiles($this->metadataDirectory, '.generation') && $ok;
        $this->clearDeferred();

        return $ok;
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws RuntimeException
     */
    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        if (!$this->supportsItem($item)) {
            return false;
        }

        return $this->persistItem($item);
    }

    private static function encodedPayload(mixed $row): ?string
    {
        return is_array($row) && is_string($row['p'] ?? null) ? $row['p'] : null;
    }

    private function deleteItemUnlocked(string $key): bool
    {
        $file = $this->fileFor($key);
        $this->invalidateOpcache($file);

        return $this->deleteFile($file);
    }

    private function fileFor(string $key): string
    {
        return $this->dataDirectory . hash('xxh128', $key) . '.php';
    }

    private function invalidateOpcache(string $file): void
    {
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws RuntimeException
     */
    private function prepareDirectories(string $baseDir, string $root): void
    {
        foreach ([$baseDir, $root, $this->dataDirectory, $this->metadataDirectory, $this->lockDirectory] as $directory) {
            $this->assertPathNotSymlink($directory, 'PHP cache directory');
            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new RuntimeException("Unable to create PHP cache directory: {$directory}");
            }
            $this->assertSecureDirectory($directory, 'PHP cache directory');
        }
        if (!is_writable($this->dataDirectory) || !is_writable($this->metadataDirectory) || !is_writable($this->lockDirectory)) {
            throw new RuntimeException('PHP cache directories are not writable.');
        }
    }

    /** @throws RuntimeException */
    private function readLiveRecordUnlocked(string $key): ?CacheRecord
    {
        $file = $this->fileFor($key);
        $this->assertRegularCacheFilePath($file);
        if (!is_file($file)) {
            return null;
        }
        $payload = self::encodedPayload(require $file);
        $blob = is_string($payload) ? base64_decode($payload, true) : false;
        $record = $this->decodeStateRecord($blob, $key);
        if (!$record instanceof CacheRecord || !$this->recordTagsAreCurrent($record)) {
            return null;
        }

        return $record;
    }

    /** @throws RuntimeException */
    private function writeRecord(string $file, string $blob): bool
    {
        $payload = var_export(base64_encode($blob), true);
        $code = "<?php\n\nreturn ['p' => {$payload}];\n";

        return $this->writeThenReplace($file, $code, $this->invalidateOpcache(...));
    }
}
