<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache;

use Infocyph\CacheLayer\Cache\AtomicCacheInterface;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Tests\Cache\Support\PausingArrayCacheValue;
use Fiber;
use FilesystemIterator;
use Memcached;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

$cleanupTree = static function (string $directory): void {
    if (!is_dir($directory)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        if (!$entry instanceof \SplFileInfo) {
            throw new \UnexpectedValueException('Unexpected filesystem iterator entry.');
        }
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($directory);
};

test('WeakMap supports the full atomic cache contract', function () {
    $cache = Cache::weakMap('atomic-weak-map-contract');
    $atomic = $cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    expect($atomic->setIfAbsent('claim', 1, 30))->toBeTrue()
        ->and($atomic->setIfAbsent('claim', 2, 30))->toBeFalse()
        ->and($atomic->compareAndSet('claim', '1', 2, 30))->toBeFalse()
        ->and($atomic->compareAndSet('claim', 1, 2, 30))->toBeTrue()
        ->and($atomic->getAndDelete('claim', 'missing'))->toBe(2)
        ->and($atomic->getAndDelete('claim', 'missing'))->toBe('missing');
});

test('file and PHP-file stores support the full atomic cache contract', function () use ($cleanupTree) {
    foreach (['file', 'phpFiles'] as $factory) {
        $directory = sys_get_temp_dir() . '/cachelayer-atomic-' . strtolower($factory) . '-' . uniqid('', true);
        try {
            $cache = $factory === 'file'
                ? Cache::file('atomic-files', $directory)
                : Cache::phpFiles('atomic-files', $directory);
            $atomic = $cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

            expect($atomic->setIfAbsent('claim', 'first', 30))->toBeTrue()
                ->and($atomic->setIfAbsent('claim', 'second', 30))->toBeFalse()
                ->and($atomic->compareAndSet('claim', 'first', 'updated', 30))->toBeTrue()
                ->and($cache->get('claim'))->toBe('updated')
                ->and($atomic->getAndDelete('claim', 'missing'))->toBe('updated')
                ->and($cache->has('claim'))->toBeFalse();
        } finally {
            $cleanupTree($directory);
        }
    }
});

test('SQLite PDO supports the full atomic cache contract', function () {
    $file = sys_get_temp_dir() . '/cachelayer-atomic-pdo-' . uniqid('', true) . '.sqlite';
    try {
        $cache = Cache::sqlite('atomic-pdo', $file);
        $atomic = $cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

        expect($atomic->setIfAbsent('claim', null, 30))->toBeTrue()
            ->and($atomic->compareAndSet('claim', null, 'updated', 30))->toBeTrue()
            ->and($atomic->getAndDelete('claim', 'missing'))->toBe('updated')
            ->and($atomic->getAndDelete('claim', 'missing'))->toBe('missing');
    } finally {
        if (is_file($file)) {
            unlink($file);
        }
    }
});

test('PDO atomics preserve newer mutations during serialization callbacks', function (string $operation): void {
    $cache = Cache::pdo('pdo-atomic-callback', 'sqlite::memory:', options: new CacheOptions(allowObjects: true, failOpen: false));
    $atomic = $cache->atomic() ?? throw new RuntimeException('PDO atomic capability is required.');
    if ($operation === 'consume') {
        expect($cache->set('item', new PausingArrayCacheValue(pauseOnRead: true)))->toBeTrue();
    } else {
        expect($cache->setTagged('item', 'before', ['group']))->toBeTrue();
    }
    if ($operation === 'claim') {
        expect($cache->invalidateTag('group'))->toBeTrue();
    }

    $value = new PausingArrayCacheValue();
    $pending = new Fiber(match ($operation) {
        'claim' => fn(): bool => $atomic->setIfAbsent('item', $value),
        'consume' => fn(): mixed => $atomic->getAndDelete('item', 'missing'),
        default => fn(): bool => $atomic->compareAndSet('item', 'before', $value),
    });
    $pending->start();
    expect($pending->isSuspended())->toBeTrue();

    $changed = match ($operation) {
        'compare-delete' => $cache->delete('item'),
        'compare-tag' => $cache->invalidateTag('group'),
        default => $cache->set('item', 'peer'),
    };
    expect($changed)->toBeTrue();
    $pending->resume();

    expect($pending->getReturn())->toBe($operation === 'consume' ? 'missing' : false)
        ->and($cache->get('item', 'missing'))->toBe(in_array($operation, ['compare-delete', 'compare-tag'], true) ? 'missing' : 'peer');
})->with(['claim', 'consume', 'compare-write', 'compare-delete', 'compare-tag']);

if (!class_exists(Memcached::class)) {
    throw new RuntimeException('Memcached extension is required for the configured atomic test matrix.');
}

$host = \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('IC_MEMCACHED_HOST') ?? \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('CACHELAYER_MEMCACHED_HOST') ?? '127.0.0.1';
$port = (int) (\Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('IC_MEMCACHED_PORT') ?? \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('CACHELAYER_MEMCACHED_PORT') ?? '11211');
$probe = new Memcached();
$probe->addServer($host, $port);
$available = $probe->set('cachelayer-atomic-probe', 'ok')
    && $probe->getResultCode() === Memcached::RES_SUCCESS;
if (!$available) {
    throw new RuntimeException('Memcached service is required for the configured atomic test matrix.');
}

test('Memcached supports CAS-backed atomic cache operations', function () use ($host, $port) {
    $client = new Memcached();
    $client->addServer($host, $port);
    $client->flush();
    $cache = Cache::memcached('atomic-memcached', [[$host, $port, 0]], $client);
    $atomic = $cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    expect($atomic->setIfAbsent('claim', 'first', 30))->toBeTrue()
        ->and($atomic->setIfAbsent('claim', 'second', 30))->toBeFalse()
        ->and($atomic->compareAndSet('claim', 'first', 'updated', 30))->toBeTrue()
        ->and($atomic->getAndDelete('claim', 'missing'))->toBe('updated')
        ->and($cache->has('claim'))->toBeFalse()
        ->and($atomic->setIfAbsent('claim', 'reclaimed', 30))->toBeTrue()
        ->and($cache->get('claim'))->toBe('reclaimed');
});


test('file PHP-file SQLite WeakMap and Memcached atomic consume discard deferred overlays', function () use ($cleanupTree, $host, $port) {
    $directory = sys_get_temp_dir() . '/cachelayer-atomic-deferred-' . uniqid('', true);
    $sqlite = $directory . '/atomic.sqlite';
    mkdir($directory, 0700, true);

    $memcached = new Memcached();
    $memcached->addServer($host, $port);
    $memcached->flush();

    $caches = [
        Cache::weakMap('atomic-deferred-weak'),
        Cache::file('atomic-deferred-file', $directory . '/file'),
        Cache::phpFiles('atomic-deferred-php', $directory . '/php'),
        Cache::sqlite('atomic-deferred-sqlite', $sqlite),
        Cache::memcached('atomic-deferred-memcached', [[$host, $port, 0]], $memcached),
    ];

    try {
        foreach ($caches as $index => $cache) {
            $key = 'consume-' . $index;
            $atomic = $cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

            expect($cache->set($key, 'stored'))->toBeTrue()
                ->and($cache->saveDeferred($cache->getItem($key)->set('pending')))->toBeTrue()
                ->and($atomic->getAndDelete($key, 'missing'))->toBe('stored')
                ->and($atomic->getAndDelete($key, 'missing'))->toBe('missing')
                ->and($cache->commit())->toBeTrue()
                ->and($cache->get($key))->toBeNull();
        }
    } finally {
        unset($caches);
        $cleanupTree($directory);
    }
});
