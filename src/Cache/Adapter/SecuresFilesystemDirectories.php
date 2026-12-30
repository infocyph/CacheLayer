<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Closure;
use DirectoryIterator;
use Infocyph\CacheLayer\Support\FilesystemTrust;
use RuntimeException;
use UnexpectedValueException;

trait SecuresFilesystemDirectories
{
    /**
     * @throws RuntimeException
     */
    protected function assertPathNotSymlink(string $path, string $label): void
    {
        if (FilesystemTrust::containsSymlink($path)) {
            throw new RuntimeException($label . " must not contain symlinks: {$path}");
        }
    }

    /** @throws RuntimeException */
    protected function assertRegularCacheFilePath(string $path): void
    {
        if (is_link($path)) {
            throw new RuntimeException('Cache data and metadata must not be symlinks.');
        }
    }

    /**
     * @throws RuntimeException
     */
    protected function assertSecureDirectory(string $path, string $label): void
    {
        $this->assertPathNotSymlink($path, $label);

        if (!is_dir($path) || !is_writable($path)) {
            throw new RuntimeException($label . " must be a writable directory: {$path}");
        }

        if (DIRECTORY_SEPARATOR === '/') {
            $perms = fileperms($path);
            if ($perms !== false && (($perms & 0x0002) === 0x0002)) {
                throw new RuntimeException($label . " must not be world-writable: {$path}");
            }
        }
    }

    /**
     * @throws RuntimeException
     */
    protected function atomicReplace(string $path, string $contents): bool
    {
        $this->assertPathNotSymlink($path . '.lock', 'Cache metadata lock file');
        $lock = fopen($path . '.lock', 'c');
        if (!is_resource($lock) || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }

            return false;
        }

        try {
            return $this->writeThenReplace($path, $contents);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    protected function deleteFile(string $path): bool
    {
        if (!is_file($path)) {
            return true;
        }

        set_error_handler(static fn(): bool => true);

        try {
            return unlink($path);
        } finally {
            restore_error_handler();
        }
    }

    /** @throws RuntimeException */
    protected function readRegularCacheFile(string $path): string|false
    {
        $this->assertRegularCacheFilePath($path);

        if (!is_file($path)) {
            return false;
        }

        $limit = str_ends_with($path, '.generation') ? 32 : $this->options()->maxPayloadBytes;
        $length = $limit === null ? null : max(1, min($limit, PHP_INT_MAX - 1) + 1);
        $bytes = file_get_contents($path, length: $length);
        if ($bytes === false && $this->requiresValidRecords) {
            throw new RuntimeException('Unable to read the stored cache file.');
        }

        return $bytes;
    }

    /** @param (Closure(string): void)|null $beforeReplace */
    protected function writeThenReplace(string $path, string $contents, ?Closure $beforeReplace = null): bool
    {
        $directory = realpath(dirname($path));
        if ($directory === false) {
            return false;
        }

        // Capture tempnam's result so a fallback file can be removed too.
        set_error_handler(static fn(): bool => true);

        try {
            $temporary = tempnam($directory, 'cl_');
        } finally {
            restore_error_handler();
        }
        if ($temporary === false) {
            return false;
        }

        $replaced = false;

        try {
            if (dirname($temporary) !== $directory
                || file_put_contents($temporary, $contents, LOCK_EX) !== strlen($contents)) {
                return false;
            }
            $beforeReplace?->__invoke($path);

            return $replaced = rename($temporary, $path);
        } finally {
            if (!$replaced) {
                $this->deleteFile($temporary);
            }
        }
    }

    /** @param (Closure(string): void)|null $beforeDelete */
    private function clearDirectoryFiles(string $directory, string $suffix, ?Closure $beforeDelete = null): bool
    {
        try {
            $files = new DirectoryIterator($directory);
        } catch (UnexpectedValueException) {
            return false;
        }

        $ok = true;
        foreach ($files as $file) {
            if (!str_ends_with($file->getFilename(), $suffix) || !$file->isFile()) {
                continue;
            }

            $path = $file->getPathname();
            $beforeDelete?->__invoke($path);
            $ok = $this->deleteFile($path) && $ok;
        }

        return $ok;
    }
}
