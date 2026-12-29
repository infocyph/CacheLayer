<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\CacheRecord;
use Psr\Cache\CacheItemInterface;
use RuntimeException;

final class PhpFilesCacheAdapter extends AbstractCacheAdapter implements AtomicCachePoolInterface
{
    use FilesystemCacheOperations;

    private const string DEFAULT_BASE_DIR = 'cachelayer/phpfiles';

    private const string FILE_TYPE = 'PHP-file';

    private const string KEY_LOCK_LABEL = 'PHP-file cache key lock';

    private string $dataDirectory;

    private string $lockDirectory;

    private string $metadataDirectory;

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws RuntimeException
     */
    public function __construct(string $namespace = 'default', ?string $baseDir = null)
    {
        $this->createDirectory($namespace, $baseDir);
    }

    #[\Override]
    public function clear(): bool
    {
        $ok = $this->clearDirectoryFiles($this->dataDirectory, '.php', $this->invalidateOpcache(...));
        $ok = $this->clearDirectoryFiles($this->metadataDirectory, '.generation') && $ok;
        $this->clearDeferred();

        return $ok;
    }

    /** @param list<string> $tags */
    #[\Override]
    public function rotateTagGenerations(array $tags): bool
    {
        return array_all(
            $tags,
            fn(string $tag): bool => $this->atomicReplace($this->metadataFileFor($tag), self::newGeneration()),
        );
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

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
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

    private function defaultBaseDirectory(): string
    {
        return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, self::DEFAULT_BASE_DIR);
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
     * @throws \InvalidArgumentException
     * @throws RuntimeException
     */
    private function persistItemUnlocked(CacheItemInterface $item): bool
    {
        $expires = CachePayloadCodec::expirationFromItem($item);
        if ($expires['ttl'] !== null && $expires['ttl'] <= 0) {
            return $this->deleteItemUnlocked($item->getKey());
        }

        $blob = $this->encodeItem($item, $expires['expiresAt']);
        $payload = var_export(base64_encode($blob), true);
        $code = "<?php\n\nreturn ['p' => {$payload}];\n";
        $file = $this->fileFor($item->getKey());
        $tmp = tempnam($this->dataDirectory, 'pc_');
        if ($tmp === false) {
            return false;
        }
        if (file_put_contents($tmp, $code, LOCK_EX) === false) {
            if (is_file($tmp)) {
                unlink($tmp);
            }

            return false;
        }
        $this->invalidateOpcache($file);
        if (!rename($tmp, $file)) {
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
}
