<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Adapter\ArrayCacheAdapter;
use Infocyph\CacheLayer\Cache\Adapter\PdoCacheAdapter;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Node\Adapter\NodeSqliteCacheAdapter;

test('signed payloads are bound to their logical cache key', function (bool $failOpen): void {
    $adapter = new ArrayCacheAdapter('tenant');
    $cache = new Cache(
        $adapter,
        options: new CacheOptions(integrityKey: random_bytes(32), failOpen: $failOpen),
        namespace: 'tenant',
    );
    expect($cache->set('alice', ['role' => 'admin']))->toBeTrue();

    $store = new ReflectionProperty($adapter, 'store');
    $records = $store->getValue($adapter);
    if (!is_array($records) || !is_string($records['tenant:d:alice'] ?? null)) {
        throw new RuntimeException('Expected a signed source record.');
    }
    $records['tenant:d:bob'] = $records['tenant:d:alice'];
    $store->setValue($adapter, $records);

    if ($failOpen) {
        expect($cache->get('bob', 'missing'))->toBe('missing')
            ->and($adapter->hasItem('bob'))->toBeFalse();

        return;
    }

    $atomic = $cache->atomic() ?? throw new RuntimeException('Expected Array atomic capability.');
    expect($cache->get('absent', 'missing'))->toBe('missing')
        ->and(fn(): mixed => $cache->get('bob'))->toThrow(CacheBackendException::class)
        ->and(fn(): iterable => $cache->getMultiple(['absent', 'bob']))->toThrow(CacheBackendException::class)
        ->and(fn(): bool => $atomic->setIfAbsent('bob', 'replacement'))->toThrow(CacheBackendException::class)
        ->and(fn(): mixed => $atomic->getAndDelete('bob'))->toThrow(CacheBackendException::class)
        ->and($store->getValue($adapter))->toBe($records)
        ->and($cache->delete('bob'))->toBeTrue()
        ->and($atomic->setIfAbsent('bob', null))->toBeTrue()
        ->and($atomic->getAndDelete('bob', 'missing'))->toBeNull();
})->with([true, false]);

test('strict signed SQL cache preserves rejected rows', function (bool $node): void {
    $connection = new PDO('sqlite::memory:');
    $adapter = static fn(): PdoCacheAdapter|NodeSqliteCacheAdapter => $node
        ? new NodeSqliteCacheAdapter($connection, 'signed-sql')
        : new PdoCacheAdapter('signed-sql', pdo: $connection);
    $legacy = new Cache($adapter(), namespace: 'signed-sql');
    $strict = new Cache(
        $adapter(),
        options: new CacheOptions(integrityKey: random_bytes(32), failOpen: false),
        namespace: 'signed-sql',
    );
    $atomic = $strict->atomic() ?? throw new RuntimeException('Expected SQL atomic capability.');

    expect($legacy->set('legacy', 'unsigned'))->toBeTrue()
        ->and($strict->get('absent', 'missing'))->toBe('missing')
        ->and(fn(): mixed => $strict->get('legacy'))->toThrow(CacheBackendException::class)
        ->and(fn(): iterable => $strict->getMultiple(['absent', 'legacy']))->toThrow(CacheBackendException::class)
        ->and(fn(): bool => $atomic->setIfAbsent('legacy', 'replacement'))->toThrow(CacheBackendException::class)
        ->and(fn(): bool => $atomic->compareAndSet('legacy', 'unsigned', 'replacement'))->toThrow(CacheBackendException::class)
        ->and(fn(): mixed => $atomic->getAndDelete('legacy'))->toThrow(CacheBackendException::class)
        ->and($legacy->get('legacy'))->toBe('unsigned')
        ->and($strict->set('legacy', null))->toBeTrue()
        ->and($atomic->getAndDelete('legacy', 'missing'))->toBeNull()
        ->and($atomic->getAndDelete('legacy', 'missing'))->toBe('missing');

    if ($node) {
        $resolver = new Fiber(static fn(): mixed => $strict->rememberFenced('resolving', static function (): string {
            Fiber::suspend();

            return 'published';
        }));
        $resolver->start();
        try {
            expect($strict->get('resolving', 'missing'))->toBe('missing')
                ->and($strict->getMultiple(['resolving'], 'missing'))->toBe(['resolving' => 'missing'])
                ->and($atomic->compareAndSet('resolving', null, 'unexpected'))->toBeFalse()
                ->and(fn(): mixed => $strict->rememberFenced('resolving', static fn(): string => 'unexpected'))
                ->toThrow(CacheBackendException::class);
        } finally {
            $resolver->resume();
        }
        expect($strict->get('resolving'))->toBe('published');
    }
})->with(['PDO SQLite' => false, 'Node SQLite' => true]);

test('signed payloads are bound to their logical cache namespace', function () {
    $options = new CacheOptions(integrityKey: random_bytes(32));
    $sourceAdapter = new ArrayCacheAdapter('tenant-a');
    $targetAdapter = new ArrayCacheAdapter('tenant-b');
    $source = new Cache($sourceAdapter, options: $options, namespace: 'tenant-a');
    $target = new Cache($targetAdapter, options: $options, namespace: 'tenant-b');

    expect($source->set('same', 'source'))->toBeTrue();

    $sourceStore = new ReflectionProperty($sourceAdapter, 'store');
    $targetStore = new ReflectionProperty($targetAdapter, 'store');
    $records = $targetStore->getValue($targetAdapter);
    $sourceRecords = $sourceStore->getValue($sourceAdapter);
    if (!is_array($records) || !is_array($sourceRecords) || !is_string($sourceRecords['tenant-a:d:same'] ?? null)) {
        throw new RuntimeException('Expected a signed source record and target store.');
    }
    $records['tenant-b:d:same'] = $sourceRecords['tenant-a:d:same'];
    $targetStore->setValue($targetAdapter, $records);

    expect($target->get('same', 'missing'))->toBe('missing')
        ->and($targetAdapter->hasItem('same'))->toBeFalse();
});

test('legacy unbound signed payloads do not satisfy bound integrity', function () {
    $integrityKey = random_bytes(32);
    $adapter = new ArrayCacheAdapter('tenant');
    $cache = new Cache(
        $adapter,
        options: new CacheOptions(integrityKey: $integrityKey),
        namespace: 'tenant',
    );

    $serialized = serialize([
        'format' => 2,
        'encoding' => 'native',
        'value' => 'legacy',
        'expires' => null,
        'tags' => [],
        'namespace' => null,
    ]);
    $plain = 'cl2:' . $serialized;
    $legacy = 'cl2-sig:' . hash_hmac('sha256', $plain, $integrityKey) . ':' . $plain;

    $store = new ReflectionProperty($adapter, 'store');
    $store->setValue($adapter, ['tenant:d:legacy' => $legacy]);

    expect($cache->get('legacy', 'missing'))->toBe('missing')
        ->and($adapter->hasItem('legacy'))->toBeFalse();
});

test('signed tier promotion preserves the logical payload identity', function () {
    $l1 = new ArrayCacheAdapter('fast-tier');
    $l2 = new ArrayCacheAdapter('slow-tier');
    $cache = Cache::tiered(
        [$l1, $l2],
        options: new CacheOptions(integrityKey: random_bytes(32)),
        namespace: 'logical-store',
    );

    expect($cache->set('record', 'value'))->toBeTrue()
        ->and($l1->clear())->toBeTrue()
        ->and($cache->get('record'))->toBe('value')
        ->and($l1->getItem('record')->isHit())->toBeTrue()
        ->and($cache->get('record'))->toBe('value');
});

test('object and closure deserialization require explicit opt-in by default', function () {
    $default = Cache::memory('secure-default');
    $closure = static fn(): string => 'closure';

    expect($default->set('object', new stdClass()))->toBeFalse()
        ->and($default->set('closure', $closure))->toBeFalse();

    $explicit = Cache::memory(
        'explicit-serialization',
        new CacheOptions(allowClosures: true, allowObjects: true),
    );

    expect($explicit->set('object', new stdClass()))->toBeTrue()
        ->and($explicit->get('object'))->toBeInstanceOf(stdClass::class)
        ->and($explicit->set('closure', $closure))->toBeTrue()
        ->and($explicit->get('closure'))->toBeInstanceOf(Closure::class);
});
