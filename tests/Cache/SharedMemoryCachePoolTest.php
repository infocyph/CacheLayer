<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache;

use Infocyph\CacheLayer\Cache\Adapter\SharedMemoryCacheAdapter;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use ReflectionClass;
use RuntimeException;

if (!function_exists('shm_attach')) {
    throw new RuntimeException('System V shared memory is required for the configured cache test matrix.');
}

test('shared memory adapter shares values across instances', function () {
    $a = Cache::sharedMemory('shm-tests');
    $b = Cache::sharedMemory('shm-tests');

    $a->set('k', 'value');

    expect($b->get('k'))->toBe('value');

    $a->clear();
});

test('System V signed operations preserve rejected native records', function (): void {
    $legacy = Cache::sharedMemory('shm-authentication-tests', segmentSize: 1_048_576);
    $strict = Cache::sharedMemory('shm-authentication-tests', segmentSize: 1_048_576, options: new CacheOptions(failOpen: false, integrityKey: random_bytes(32)));
    $legacy->clear();

    try {
        \Infocyph\CacheLayer\Tests\Support\CacheFixture::assertRejectedNativeState($legacy, $strict);
    } finally {
        $legacy->clear();
    }
});

test('shared memory adapter uses private filesystem and segment permissions', function () {
    $adapter = new SharedMemoryCacheAdapter('shm-security-tests');
    $reflection = new ReflectionClass($adapter);
    $tokenFile = $reflection->getProperty('tokenFile')->getValue($adapter);

    if (!is_string($tokenFile) || !is_file($tokenFile)) {
        throw new RuntimeException('Expected a shared-memory token file.');
    }
    $permissions = fileperms($tokenFile);
    if ($permissions === false) {
        throw new RuntimeException('Unable to read token file permissions.');
    }
    expect($permissions & 0x0002)->toBe(0);

    $adapter->clear();
});

test('shared memory capacity failures preserve live records and segment ownership', function (): void {
    $namespace = 'shm-capacity-' . bin2hex(random_bytes(8));
    $adapter = new SharedMemoryCacheAdapter($namespace, 1_048_576);
    $cache = new Cache($adapter, options: new CacheOptions(failOpen: false));
    $atomic = $cache->atomic() ?? throw new RuntimeException('Shared memory atomic capability is required.');
    $oversized = str_repeat('a', 1_200_000);
    $segment = new ReflectionClass($adapter)->getProperty('segment')->getValue($adapter);
    $token = new ReflectionClass($adapter)->getProperty('tokenFile')->getValue($adapter);
    if (!$segment instanceof \SysvSharedMemory || !is_string($token)) {
        throw new RuntimeException('Expected an isolated shared memory segment.');
    }

    try {
        expect($cache->setTagged('tracked', 'live', ['group']))->toBeTrue()
            ->and($cache->set('primary', 'original'))->toBeTrue();

        set_error_handler(static fn(int $level, string $message): bool => (
            $level === E_WARNING && str_contains($message, 'Not enough shared memory left')
        ));

        try {
            expect($cache->set('primary', $oversized))->toBeFalse()
                ->and($cache->setMultiple(['secondary' => 'new', 'primary' => $oversized]))->toBeFalse()
                ->and($atomic->setIfAbsent('claim', $oversized))->toBeFalse();
        } finally {
            restore_error_handler();
        }

        set_error_handler(static function (int $level, string $message): never {
            throw new \ErrorException($message, severity: $level);
        });

        try {
            expect(fn(): bool => $atomic->compareAndSet('primary', 'original', $oversized))->toThrow(CacheBackendException::class);
        } finally {
            restore_error_handler();
        }

        $peer = Cache::sharedMemory($namespace, 1_048_576);
        expect($peer->get('primary'))->toBe('original')
            ->and($peer->get('tracked'))->toBe('live')
            ->and($peer->has('secondary'))->toBeFalse()
            ->and($peer->has('claim'))->toBeFalse()
            ->and($peer->set('primary', 'replaced'))->toBeTrue()
            ->and($cache->get('primary'))->toBe('replaced');
    } finally {
        unset($peer);
        shm_remove($segment);
        unlink($token);
    }
});

test('shared memory namespace clear cannot affect another namespace', function () {
    $first = Cache::sharedMemory('shm-isolation-a');
    $second = Cache::sharedMemory('shm-isolation-b');

    $first->set('key', 'first');
    $second->set('key', 'second');
    $first->clear();

    expect($first->get('key'))->toBeNull()
        ->and($second->get('key'))->toBe('second');

    $second->clear();
});

test('shared memory exposes atomic capability across instances', function () {
    $first = Cache::sharedMemory('shm-atomic');
    $second = Cache::sharedMemory('shm-atomic');
    $firstAtomic = $first->atomic() ?? throw new \RuntimeException('The first store must support atomic operations.');
    $secondAtomic = $second->atomic() ?? throw new \RuntimeException('The second store must support atomic operations.');

    expect($firstAtomic->setIfAbsent('claim', 'first', 30))->toBeTrue()
        ->and($secondAtomic->setIfAbsent('claim', 'second', 30))->toBeFalse()
        ->and($second->get('claim'))->toBe('first');

    $first->clear();
});

test('shared memory compare-and-set is strict and visible across instances', function () {
    $first = Cache::sharedMemory('shm-cas');
    $second = Cache::sharedMemory('shm-cas');
    $atomic = $second->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $first->set('state', 1, 30);

    expect($atomic->compareAndSet('state', '1', 2, 30))->toBeFalse()
        ->and($atomic->compareAndSet('state', 1, 2, 30))->toBeTrue()
        ->and($atomic->compareAndSet('state', 1, 3, 30))->toBeFalse()
        ->and($first->get('state'))->toBe(2);

    $first->clear();
});

test('shared memory compare-and-set validates tagged state inside its lock domain', function () {
    $cache = Cache::sharedMemory('shm-tagged-cas');
    $atomic = $cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    $cache->setTagged('current', 'v1', ['group-current'], 30);
    expect($atomic->compareAndSet('current', 'v1', 'v2', 30))->toBeTrue()
        ->and($cache->get('current'))->toBe('v2');

    $cache->setTagged('stale', 'v1', ['group-stale'], 30);
    $cache->invalidateTag('group-stale');
    expect($atomic->compareAndSet('stale', 'v1', 'v2', 30))->toBeFalse();

    $cache->clear();
});

test('shared memory compare-and-set replacement honors ttl', function () {
    $cache = Cache::sharedMemory('shm-cas-ttl');
    $atomic = $cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $cache->set('state', 'v1', 30);

    expect($atomic->compareAndSet('state', 'v1', 'v2', 1))->toBeTrue();
    usleep(2_000_000);

    expect($cache->get('state'))->toBeNull();
    $cache->clear();
});

test('shared memory atomic consume returns a value exactly once across instances', function () {
    $first = Cache::sharedMemory('shm-consume');
    $second = Cache::sharedMemory('shm-consume');
    $atomic = $second->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $first->set('state', ['ok' => true], 30);

    expect($atomic->getAndDelete('state', 'missing'))->toBe(['ok' => true])
        ->and($first->get('state'))->toBeNull()
        ->and($atomic->getAndDelete('state', 'missing'))->toBe('missing');

    $first->clear();
});

test('shared memory atomic set reclaims expired and tag-invalidated state', function () {
    $cache = Cache::sharedMemory('shm-stale');
    $atomic = $cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    $cache->set('expired', 'old', 1);
    usleep(2_000_000);
    expect($atomic->setIfAbsent('expired', 'new', 30))->toBeTrue()
        ->and($cache->get('expired'))->toBe('new');

    $cache->setTagged('tagged', 'old', ['group'], 30);
    $cache->invalidateTag('group');
    expect($atomic->setIfAbsent('tagged', 'new', 30))->toBeTrue()
        ->and($cache->get('tagged'))->toBe('new');

    $cache->clear();
});

test('shared memory atomic claim has one winner under process contention', function () {
    expect(function_exists('pcntl_fork'))->toBeTrue();

    $namespace = 'shm-contention-' . bin2hex(random_bytes(8));
    $cache = Cache::sharedMemory($namespace);
    $cache->clear();
    $directory = sys_get_temp_dir() . '/cachelayer-shm-contention-' . uniqid('', true);
    mkdir($directory, 0700, true);
    $children = [];

    for ($worker = 0; $worker < 4; $worker++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $workerCache = Cache::sharedMemory($namespace);
            $atomic = $workerCache->atomic();
            $won = $atomic?->setIfAbsent('claim', $worker, 30) === true;
            $written = file_put_contents($directory . '/' . $worker, $won ? '1' : '0');
            pcntl_exec(PHP_BINARY, ['-r', $written === 1 ? '' : 'throw new RuntimeException("Unable to write contender result.");']);

            throw new RuntimeException('Unable to terminate shared-memory contender.');
        }
        if ($pid < 0) {
            throw new RuntimeException('Unable to fork a cache contention process.');
        }
        $children[] = $pid;
    }

    foreach ($children as $pid) {
        expect(\Infocyph\CacheLayer\Tests\Support\CacheFixture::waitForChild($pid))->toBe(0);
    }

    $wins = 0;
    $files = glob($directory . '/*');
    if ($files === false) {
        throw new RuntimeException('Unable to enumerate cache test files.');
    }
    foreach ($files as $file) {
        $wins += file_get_contents($file) === '1' ? 1 : 0;
        unlink($file);
    }
    rmdir($directory);

    expect($wins)->toBe(1)
        ->and($cache->has('claim'))->toBeTrue();

    $cache->clear();
});

test('shared memory atomic consume discards deferred overlays without resurrection', function () {
    $cache = Cache::sharedMemory('shm-deferred-consume');
    $atomic = $cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    expect($cache->set('state', 'stored'))->toBeTrue()
        ->and($cache->saveDeferred($cache->getItem('state')->set('pending')))->toBeTrue()
        ->and($atomic->getAndDelete('state', 'missing'))->toBe('stored')
        ->and($atomic->getAndDelete('state', 'missing'))->toBe('missing')
        ->and($cache->commit())->toBeTrue()
        ->and($cache->get('state'))->toBeNull();

    $cache->clear();
});

test('shared memory commits queued items before the adapter is collected', function (): void {
    $namespace = 'shm-deferred-destruction';
    $reader = new SharedMemoryCacheAdapter($namespace);
    $reader->clear();

    try {
        $writer = new SharedMemoryCacheAdapter($namespace);
        $item = $writer->createItem('pending')->set('saved-on-release');
        expect($writer->saveDeferred($item))->toBeTrue()
            ->and($reader->getItem('pending')->isHit())->toBeFalse();
        unset($item, $writer);
        gc_collect_cycles();

        expect($reader->getItem('pending')->get())->toBe('saved-on-release');
    } finally {
        $reader->clear();
    }
});
