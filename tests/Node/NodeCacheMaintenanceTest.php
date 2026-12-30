<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Node;

use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Node\Adapter\NodeSqliteCacheAdapter;
use Infocyph\CacheLayer\Node\Connection\NodeSqliteConnection;
use Infocyph\CacheLayer\Node\Exception\NodeCacheConfigurationException;
use Infocyph\CacheLayer\Node\Maintenance\NodeCacheMaintenance;
use Infocyph\CacheLayer\Node\Maintenance\NodeCachePruner;
use Infocyph\CacheLayer\Node\NodeCache;
use Infocyph\CacheLayer\Node\NodeCacheConfig;
use Infocyph\CacheLayer\Tests\Support\CacheFixture;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

$maintenanceFixtureDirectory = '';
$maintenanceFixtureConfig = new NodeCacheConfig(sys_get_temp_dir() . '/cachelayer-maintenance-fixture.sqlite', 'maintenance', apcuEnabled: false);

beforeEach(function () use (&$maintenanceFixtureDirectory, &$maintenanceFixtureConfig): void {
    $maintenanceFixtureDirectory = sys_get_temp_dir() . '/cachelayer-maintenance-' . uniqid();
    $maintenanceFixtureConfig = new NodeCacheConfig(
        $maintenanceFixtureDirectory . '/cache.sqlite',
        'maintenance',
        apcuEnabled: false,
    );
});

afterEach(function () use (&$maintenanceFixtureDirectory): void {
    if (!is_dir($maintenanceFixtureDirectory)) {
        return;
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($maintenanceFixtureDirectory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        if (!$file instanceof \SplFileInfo) {
            throw new \UnexpectedValueException('Unexpected filesystem iterator entry.');
        }
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($maintenanceFixtureDirectory);
});

it('runs one bounded prune checkpoint and optimize maintenance unit', function () use (&$maintenanceFixtureConfig): void {
    $connection = NodeSqliteConnection::create($maintenanceFixtureConfig);
    new NodeSqliteCacheAdapter($connection, $maintenanceFixtureConfig->namespace);
    $statement = $connection->prepare(
        'INSERT INTO cachelayer_node_entries (namespace, cache_key, payload, expires_at) VALUES (?, ?, ?, ?)',
    );
    $statement->execute([
        $maintenanceFixtureConfig->namespace,
        'expired',
        'unused',
        time() - 1,
    ]);
    $maintenance = new NodeCacheMaintenance(
        $connection,
        new NodeCachePruner($connection, $maintenanceFixtureConfig->namespace),
    );

    expect($maintenance->cycle(pruneLimit: 1, checkpoint: true, optimize: true))->toBe(1)
        ->and(\Infocyph\CacheLayer\Tests\Support\CacheFixture::countRows(
            $connection,
            "SELECT COUNT(*) FROM cachelayer_node_entries WHERE cache_key = 'expired'",
        ))->toBe(0);
});

it('enforces Node SQLite data pages and applies the configured WAL budgets', function () use (&$maintenanceFixtureConfig): void {
    $config = new NodeCacheConfig(
        $maintenanceFixtureConfig->sqliteFile,
        apcuEnabled: false,
        options: new CacheOptions(failOpen: false),
        maxDatabasePages: 16,
        walAutoCheckpointPages: 4,
        journalSizeLimitBytes: 8_192,
    );
    $probe = NodeSqliteConnection::create($config);
    expect(CacheFixture::countRows($probe, 'PRAGMA max_page_count'))->toBe(16)
        ->and(CacheFixture::countRows($probe, 'PRAGMA wal_autocheckpoint'))->toBe(4)
        ->and(CacheFixture::countRows($probe, 'PRAGMA journal_size_limit'))->toBe(8_192);

    $pageBytes = CacheFixture::countRows($probe, 'PRAGMA page_size');
    $cache = NodeCache::create($config);
    expect($cache->set('seed', 'kept'))->toBeTrue()
        ->and(fn(): bool => $cache->set('over-budget', str_repeat('x', $pageBytes * 17)))
        ->toThrow(CacheBackendException::class)
        ->and($cache->get('seed'))->toBe('kept')
        ->and($cache->has('over-budget'))->toBeFalse()
        ->and(CacheFixture::countRows($probe, 'PRAGMA page_count'))->toBeLessThanOrEqual(16)
        ->and(fn() => NodeSqliteConnection::create(new NodeCacheConfig($config->sqliteFile, maxDatabasePages: 1)))
        ->toThrow(NodeCacheConfigurationException::class);
});
