<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache;

use Infocyph\CacheLayer\Cache\Adapter\ArrayCacheAdapter;
use Fiber;
use FilesystemIterator;
use Generator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionProperty;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Tests\Cache\Support\PausingArrayCacheValue;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;

$tieredFixtureCache = Cache::nullStore();
$tieredFixtureL1 = new ArrayCacheAdapter('tier-fixture-placeholder-l1');
$tieredFixtureL2 = new ArrayCacheAdapter('tier-fixture-placeholder-l2');

beforeEach(function () use (&$tieredFixtureCache, &$tieredFixtureL1, &$tieredFixtureL2): void {
    $tieredFixtureL1 = new ArrayCacheAdapter('l1');
    $tieredFixtureL2 = new ArrayCacheAdapter('l2');
    $tieredFixtureCache = Cache::tiered([$tieredFixtureL1, $tieredFixtureL2]);
});

test('tiered adapter writes through all pools', function () use (&$tieredFixtureCache, &$tieredFixtureL1, &$tieredFixtureL2): void {
    $tieredFixtureCache->set('k', 'value');

    expect($tieredFixtureL1->getItem('k')->isHit())->toBeTrue()
        ->and($tieredFixtureL2->getItem('k')->isHit())->toBeTrue();
});

test('tiered adapter promotes value from lower tier to upper tier', function () use (&$tieredFixtureCache, &$tieredFixtureL1, &$tieredFixtureL2): void {
    $item = $tieredFixtureL2->getItem('promote');
    $item->set('from-l2')->save();

    expect($tieredFixtureL1->getItem('promote')->isHit())->toBeFalse();

    expect($tieredFixtureCache->get('promote'))->toBe('from-l2')
        ->and($tieredFixtureL1->getItem('promote')->isHit())->toBeTrue();
});

test('upper tier TTL caps apply to writes and promotions without extending a shorter deadline', function (): void {
    $l1 = new ArrayCacheAdapter('tier-ttl-l1');
    $l2 = new ArrayCacheAdapter('tier-ttl-l2');
    $authority = new ArrayCacheAdapter('tier-ttl-authority');
    $cache = Cache::tiered([$l1, $l2, $authority], upperTierTtlSeconds: [30, 120]);
    $expiresAt = time() + 5;

    expect($cache->set('single', 'value'))->toBeTrue()
        ->and($cache->setMultiple(['bulk-a' => false, 'bulk-b' => null]))->toBeTrue()
        ->and($cache->save($cache->getItem('short')->set('short')->expiresAt(new \DateTimeImmutable()->setTimestamp($expiresAt))))->toBeTrue();

    foreach (['single', 'bulk-a', 'bulk-b'] as $key) {
        expect($l1->getItem($key)->ttlSeconds())->toBeGreaterThan(0)->toBeLessThanOrEqual(30)
            ->and($l2->getItem($key)->ttlSeconds())->toBeGreaterThan(30)->toBeLessThanOrEqual(120)
            ->and($authority->getItem($key)->expirationTimestamp())->toBeNull();
    }
    expect($l1->getItem('short')->expirationTimestamp())->toBe($expiresAt)
        ->and($l2->getItem('short')->expirationTimestamp())->toBe($expiresAt)
        ->and($authority->getItem('short')->expirationTimestamp())->toBe($expiresAt);

    $l1->clear();
    $l2->clear();

    expect($cache->get('single'))->toBe('value')
        ->and($cache->getMultiple(['bulk-a', 'bulk-b']))->toBe(['bulk-a' => false, 'bulk-b' => null])
        ->and($l1->getItem('single')->ttlSeconds())->toBeGreaterThan(0)->toBeLessThanOrEqual(30)
        ->and($l2->getItem('bulk-a')->ttlSeconds())->toBeGreaterThan(30)->toBeLessThanOrEqual(120)
        ->and($l1->getItem('bulk-b')->isHit())->toBeTrue();
});

test('tiered reads can disable promotion without changing writes', function (): void {
    $upper = new ArrayCacheAdapter('tier-no-promotion-upper');
    $lower = new ArrayCacheAdapter('tier-no-promotion-lower');
    $cache = Cache::tiered([$upper, $lower], promoteOnRead: false);
    $lower->save($lower->createItem('single')->set('single'));
    $lower->save($lower->createItem('bulk')->set('bulk'));

    expect($cache->get('single'))->toBe('single')
        ->and($cache->getMultiple(['bulk']))->toBe(['bulk' => 'bulk'])
        ->and($upper->hasItem('single'))->toBeFalse()
        ->and($upper->hasItem('bulk'))->toBeFalse()
        ->and($cache->set('write', true))->toBeTrue()
        ->and($upper->hasItem('write'))->toBeTrue();
});

test('request memo scopes isolate lookups and invalidate local values on scoped mutations', function (): void {
    $cache = Cache::memory('request-memo-test');
    expect($cache->set('entry', 'first'))->toBeTrue();

    $retired = $cache->withRequestMemo(function (Cache $request) use ($cache): Cache {
        expect($request->get('entry'))->toBe('first')
            ->and($cache->set('entry', 'another request'))->toBeTrue()
            ->and($request->get('entry'))->toBe('first')
            ->and($cache->withRequestMemo(static fn(Cache $peer): mixed => $peer->get('entry')))->toBe('another request')
            ->and($request->set('entry', 'local write'))->toBeTrue()
            ->and($request->get('entry'))->toBe('local write')
            ->and($request->delete('entry'))->toBeTrue()
            ->and($request->get('entry', 'missing'))->toBe('missing');

        expect($request->setTagged('tagged', null, ['group']))->toBeTrue()
            ->and($request->getMultiple(['tagged'], 'missing'))->toBe(['tagged' => null])
            ->and($request->invalidateTag('group'))->toBeTrue()
            ->and($request->get('tagged', 'missing'))->toBe('missing')
            ->and($request->set('entry', 'scoped'))->toBeTrue()
            ->and($request->get('entry'))->toBe('scoped');

        return $request;
    });

    expect($cache->set('entry', 'after scope'))->toBeTrue()
        ->and($retired->get('entry'))->toBe('after scope')
        ->and($retired->set('entry', 'through retired scope'))->toBeTrue()
        ->and($cache->get('entry'))->toBe('through retired scope');
});

test('request memo teardown retires a suspended promotion after an exception', function (): void {
    $cache = Cache::memory('request-memo-fiber', new CacheOptions(allowObjects: true));
    expect($cache->set('entry', new PausingArrayCacheValue(pauseOnRead: true, pauseOnWriteAfterRead: true)))->toBeTrue();

    $escaped = null;
    $reader = null;
    expect(function () use ($cache, &$escaped, &$reader): void {
        $cache->withRequestMemo(function (Cache $request) use (&$escaped, &$reader): never {
            $escaped = $request;
            $reader = new Fiber(static fn(): mixed => $request->get('entry'));
            $reader->start();
            expect($reader->isSuspended())->toBeTrue();
            $reader->resume();
            expect($reader->isSuspended())->toBeTrue();

            throw new \RuntimeException('request failed');
        });
    })->toThrow(\RuntimeException::class, 'request failed');
    if (!$escaped instanceof Cache || !$reader instanceof Fiber) {
        throw new \RuntimeException('Expected a suspended scope fixture.');
    }

    expect($cache->set('entry', 'current'))->toBeTrue();
    $reader->resume();
    expect($reader->isTerminated())->toBeTrue()
        ->and($escaped->get('entry'))->toBe('current')
        ->and($cache->set('entry', 'next'))->toBeTrue()
        ->and($escaped->get('entry'))->toBe('next');
});

test('authority-only construction initializes only the final tier', function (): void {
    $tiers = [
        ['driver' => 'unavailable-upper'],
        ['driver' => 'memory', 'namespace' => 'authority-only-init'],
    ];
    $cache = Cache::tiered($tiers, authoritativeOnly: true);

    expect($cache->set('entry', 'authority'))->toBeTrue()
        ->and($cache->get('entry'))->toBe('authority')
        ->and($cache->atomic())->toBeInstanceOf(\Infocyph\CacheLayer\Cache\AtomicCacheInterface::class)
        ->and(fn(): Cache => Cache::tiered($tiers))->toThrow(CacheInvalidArgumentException::class);
});

test('disposable tier reads can bypass and reconcile upper pools without clearing the authority', function (): void {
    $upper = new ArrayCacheAdapter('recovery-upper');
    $authority = new ArrayCacheAdapter('recovery-authority');
    $cache = Cache::tiered([$upper, $authority]);
    $upper->save($upper->createItem('record')->set('stale'));
    $authority->save($authority->createItem('record')->set('current'));

    expect($cache->get('record'))->toBe('stale');
    $cache->bypassUpperTierReads();
    expect($cache->get('record'))->toBe('current')
        ->and($cache->getMultiple(['record', 'missing']))->toBe(['record' => 'current', 'missing' => null])
        ->and($upper->getItem('record')->get())->toBe('stale')
        ->and($cache->reconcileUpperTiers())->toBeTrue()
        ->and($upper->getItem('record')->isHit())->toBeFalse()
        ->and($authority->getItem('record')->get())->toBe('current')
        ->and($cache->get('record'))->toBe('current')
        ->and($upper->getItem('record')->get())->toBe('current');
});

test('tier recovery rejects an upper pool that is also the authority', function (): void {
    $pool = new ArrayCacheAdapter('recovery-alias');
    $cache = Cache::tiered([$pool, $pool]);
    $pool->save($pool->createItem('record')->set('current'));

    expect($cache->reconcileUpperTiers())->toBeFalse()
        ->and($pool->getItem('record')->get())->toBe('current');
});

test('authority-only peers ignore independent upper entries across mutation and recovery', function (): void {
    $upper = new ArrayCacheAdapter('tier-peer-upper');
    $otherUpper = new ArrayCacheAdapter('tier-peer-other-upper');
    $authority = new ArrayCacheAdapter('tier-peer-authority');
    $ordinary = Cache::tiered([$upper, $authority]);
    $writer = Cache::tiered([$otherUpper, $authority]);
    $strict = Cache::tiered([$upper, $authority], authoritativeOnly: true);

    expect($ordinary->set('shared', 'earlier'))->toBeTrue()
        ->and($writer->set('shared', 'current'))->toBeTrue()
        ->and($strict->get('shared'))->toBe('current')
        ->and($writer->delete('shared'))->toBeTrue()
        ->and($strict->has('shared'))->toBeFalse()
        ->and($writer->clear())->toBeTrue()
        ->and($strict->getMultiple(['shared']))->toBe(['shared' => null]);
});

test('tier TTL configuration rejects a nonpositive cap or a cap on the authority', function (): void {
    $tiers = [new ArrayCacheAdapter('invalid-cap-upper'), new ArrayCacheAdapter('invalid-cap-authority')];

    expect(fn(): Cache => Cache::tiered($tiers, upperTierTtlSeconds: [0]))
        ->toThrow(\InvalidArgumentException::class)
        ->and(fn(): Cache => Cache::tiered($tiers, upperTierTtlSeconds: [1 => 5]))
        ->toThrow(\InvalidArgumentException::class)
        ->and(fn(): Cache => Cache::tiered($tiers, authoritativeOnly: true, upperTierTtlSeconds: [5]))
        ->toThrow(\InvalidArgumentException::class);
});

test('detailed tier metrics count examined keys and promotion outcomes', function (): void {
    $upper = new ArrayCacheAdapter('metrics-upper', maxRetainedBytes: 256);
    $lower = new ArrayCacheAdapter('metrics-authority');
    $cache = Cache::tiered([$upper, $lower], options: new CacheOptions(detailedMetrics: true));
    $large = str_repeat('a', 4_096);
    $lower->save($lower->createItem('first')->set('first'));
    $lower->save($lower->createItem('batch')->set('batch'));
    $lower->save($lower->createItem('large')->set($large));

    expect($cache->get('first'))->toBe('first')
        ->and($cache->get('first'))->toBe('first')
        ->and($cache->getMultiple(['batch', 'missing']))->toBe(['batch' => 'batch', 'missing' => null])
        ->and($cache->get('large'))->toBe($large);

    $metrics = $cache->exportMetrics()['tiered'] ?? [];
    expect($metrics['tier_0_hits'] ?? 0)->toBe(1)
        ->and($metrics['tier_0_misses'] ?? 0)->toBe(4)
        ->and($metrics['tier_1_hits'] ?? 0)->toBe(3)
        ->and($metrics['tier_1_misses'] ?? 0)->toBe(1)
        ->and($metrics['tier_0_promoted_keys'] ?? 0)->toBe(2)
        ->and($metrics['tier_0_failed_promotion_keys'] ?? 0)->toBe(1)
        ->and($metrics['promotion_batch'] ?? 0)->toBe(1);
});

test('tiered cache supports descriptor array tiers', function () {
    $cache = Cache::tiered([
        ['driver' => 'memory', 'namespace' => 'tiered-l1'],
        ['driver' => 'memory', 'namespace' => 'tiered-l2'],
    ]);

    expect($cache->set('k', 'v'))->toBeTrue()
        ->and($cache->get('k'))->toBe('v');
});

test('tiered cache can skip L1 write-through on save', function () {
    $l1 = new ArrayCacheAdapter('skip-l1');
    $l2 = new ArrayCacheAdapter('skip-l2');
    $cache = Cache::tiered([$l1, $l2], writeToL1: false);

    $cache->set('x', 'X');

    expect($l1->getItem('x')->isHit())->toBeFalse()
        ->and($l2->getItem('x')->isHit())->toBeTrue();

    expect($cache->get('x'))->toBe('X')
        ->and($l1->getItem('x')->isHit())->toBeTrue();
});

test('tiered tag validation follows the authoritative last tier', function () {
    $l1 = new ArrayCacheAdapter('tier-disagreement');
    $l2 = new ArrayCacheAdapter('tier-disagreement');
    $cache = Cache::tiered([$l1, $l2]);
    $cache->setTagged('tagged', 'value', ['products']);

    expect($cache->get('tagged'))->toBe('value');
    $l2->rotateTagGenerations(['products']);
    expect($cache->get('tagged'))->toBeNull();
});

test('tiered cache rejects unsupported driver descriptors', function () {
    expect(fn() => Cache::tiered([['driver' => 'unknown-tier']]))
        ->toThrow(CacheInvalidArgumentException::class);
});


test('skipped L1 write-through invalidates promoted values before later reads', function () {
    $l1 = new ArrayCacheAdapter('skip-stale');
    $l2 = new ArrayCacheAdapter('skip-stale');
    $cache = Cache::tiered([$l1, $l2], writeToL1: false);

    expect($cache->set('single', 'old'))->toBeTrue()
        ->and($cache->get('single'))->toBe('old')
        ->and($l1->getItem('single')->get())->toBe('old')
        ->and($cache->set('single', 'new'))->toBeTrue()
        ->and($l1->getItem('single')->isHit())->toBeFalse()
        ->and($cache->get('single'))->toBe('new');

    expect($cache->setMultiple(['one' => 'old-1', 'two' => 'old-2']))->toBeTrue()
        ->and($cache->getMultiple(['one', 'two']))->toBe(['one' => 'old-1', 'two' => 'old-2'])
        ->and($cache->setMultiple(['one' => 'new-1', 'two' => 'new-2']))->toBeTrue()
        ->and($l1->getItem('one')->isHit())->toBeFalse()
        ->and($l1->getItem('two')->isHit())->toBeFalse()
        ->and($cache->getMultiple(['one', 'two']))->toBe(['one' => 'new-1', 'two' => 'new-2']);
});

test('tiered bulk reads preserve numeric-string logical keys', function () {
    $l1 = new ArrayCacheAdapter('numeric-tier');
    $l2 = new ArrayCacheAdapter('numeric-tier');
    $cache = Cache::tiered([$l1, $l2], writeToL1: false);

    $outsideIntegerRange = (string) PHP_INT_MAX . '0';
    foreach (['0', '123', '-1', '01', '-0', $outsideIntegerRange] as $key) {
        expect($cache->set($key, 'value-' . $key))->toBeTrue();
    }
    expect($cache->set('null', null))->toBeTrue();

    $keys = static function () use ($outsideIntegerRange): Generator {
        yield from ['0', '123', 'missing', '-1', '01', '-0', $outsideIntegerRange, '123', 'null'];
    };
    $actual = [];
    foreach ($cache->getMultiple($keys(), 'default') as $key => $value) {
        $actual[] = [$key, $value];
    }

    expect($actual)->toBe([
        ['0', 'value-0'],
        ['123', 'value-123'],
        ['missing', 'default'],
        ['-1', 'value--1'],
        ['01', 'value-01'],
        ['-0', 'value--0'],
        [$outsideIntegerRange, 'value-' . $outsideIntegerRange],
        ['123', 'value-123'],
        ['null', null],
    ]);
});


test('tiered L1 remains fenced after unrelated successful writes until full clear', function () {
    $l1 = new ArrayCacheAdapter('fenced-l1');
    $l2 = new ArrayCacheAdapter('fenced-l2');
    $cache = Cache::tiered([$l1, $l2]);
    $adapter = (new ReflectionClass($cache))->getProperty('adapter')->getValue($cache);
    if (!$adapter instanceof \Infocyph\CacheLayer\Cache\Adapter\TieredCacheAdapter) {
        throw new \RuntimeException('Expected a tiered cache adapter.');
    }

    expect($cache->set('x', 'old'))->toBeTrue();
    $l2->save($l2->getItem('x')->set('new'));

    $readable = new ReflectionProperty($adapter, 'l1Readable');
    $readable->setValue($adapter, false);

    expect($cache->get('x'))->toBe('new')
        ->and($cache->set('unrelated', 'value'))->toBeTrue()
        ->and($readable->getValue($adapter))->toBeFalse()
        ->and($cache->get('x'))->toBe('new')
        ->and($cache->delete('unrelated'))->toBeTrue()
        ->and($readable->getValue($adapter))->toBeFalse()
        ->and($cache->get('x'))->toBe('new')
        ->and($cache->clear())->toBeTrue()
        ->and($readable->getValue($adapter))->toBeTrue();
});

test('tier mutation failures fence reads until a complete clear', function (string $operation, bool $throws, bool $failOpen): void {
    $directory = sys_get_temp_dir() . '/cachelayer-tier-failure-' . bin2hex(random_bytes(6));
    $l1 = new \Infocyph\CacheLayer\Tests\Cache\Support\FaultingFileCacheAdapter('fault', $directory);
    $l2 = new ArrayCacheAdapter('fault');
    $cache = Cache::tiered([$l1, $l2], options: new \Infocyph\CacheLayer\Cache\CacheOptions(failOpen: $failOpen));
    $cache->set('x', 'old');
    $l2->save($l2->getItem('x')->set('new'));
    $l1->failure = $operation;
    $l1->throws = $throws;

    $mutate = match ($operation) {
        'clear' => fn(): bool => $cache->clear(),
        'save' => fn(): bool => $cache->set('unrelated', 'value'),
        'saveItems' => fn(): bool => $cache->setMultiple(['unrelated' => 'value']),
        'deleteItem' => fn(): bool => $cache->delete('unrelated'),
        'deleteItems' => fn(): bool => $cache->deleteMultiple(['unrelated']),
        default => throw new \InvalidArgumentException('Unknown test mutation operation.'),
    };

    try {
        if ($throws && !$failOpen) {
            expect($mutate)->toThrow(\Infocyph\CacheLayer\Exceptions\CacheBackendException::class);
        } else {
            expect($mutate())->toBeFalse();
        }
        $expected = $l2->getItem('x')->get();
        expect($cache->get('x'))->toBe($expected);
        $l1->failure = 'clear';
        $l1->throws = false;
        expect($cache->reconcileUpperTiers())->toBeFalse()
            ->and($cache->get('x'))->toBe($expected);
        $l1->failure = null;
        $cache->set('unrelated', 'recovered');
        expect($cache->get('x'))->toBe($expected)
            ->and($cache->reconcileUpperTiers())->toBeTrue()
            ->and($cache->get('x'))->toBe($expected)
            ->and($cache->clear())->toBeTrue()
            ->and($l1->getItem('x')->isHit())->toBeFalse()
            ->and($cache->get('x'))->toBeNull();
    } finally {
        $l1->failure = null;
        $l1->clear();
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo) {
                throw new \UnexpectedValueException('Unexpected filesystem iterator entry.');
            }
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
})->with(['clear', 'save', 'saveItems', 'deleteItem', 'deleteItems'])->with([false, true])->with([false, true]);


test('skipped writes and failed promotions keep every upper tier fenced', function (string $operation, bool $throws, bool $bulk): void {
    $directory = sys_get_temp_dir() . '/cachelayer-tier-promotion-' . bin2hex(random_bytes(6));
    $l1 = new \Infocyph\CacheLayer\Tests\Cache\Support\FaultingFileCacheAdapter('promotion', $directory);
    $middle = new ArrayCacheAdapter('middle');
    $last = new ArrayCacheAdapter('last');
    $cache = Cache::tiered([$l1, $middle, $last], writeToL1: $operation !== 'skip');
    $cache->set('x', 'old');
    $cache->get('x');
    $last->save($last->getItem('x')->set('new'));
    $l1->throws = $throws;
    $l1->failure = $operation === 'skip' ? 'deleteItems' : ($bulk ? 'saveItems' : 'save');

    try {
        if ($operation === 'skip') {
            expect($bulk ? $cache->setMultiple(['x' => 'new']) : $cache->set('x', 'new'))->toBeFalse();
        } else {
            $last->save($last->getItem('promote')->set('authoritative'));
            $bulk ? $cache->getMultiple(['promote']) : $cache->get('promote');
        }
        expect($cache->get('x'))->toBe('new')
            ->and($cache->getMultiple(['x']))->toBe(['x' => 'new']);
        $l1->failure = null;
        $cache->set('unrelated', 'value');
        expect($cache->get('x'))->toBe('new');
        $cache->clear();
    } finally {
        $l1->failure = null;
        $l1->clear();
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo) {
                throw new \UnexpectedValueException('Unexpected filesystem iterator entry.');
            }
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
})->with(['skip', 'promote'])->with([false, true])->with([false, true]);

test('tier descriptors reject invalid namespace and timeout values before opening a backend', function (): void {
    foreach ([42, false, null, []] as $namespace) {
        expect(fn() => Cache::tiered([['driver' => 'memory', 'namespace' => $namespace]]))
            ->toThrow(\Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException::class);
    }
    foreach ([NAN, INF, -1.0] as $timeout) {
        expect(fn() => Cache::tiered([['driver' => 'redis_cluster', 'timeout' => $timeout]]))
            ->toThrow(\Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException::class);
    }
});


test('tiered atomic operations require authoritative-only reads', function (): void {
    $upper = new \Infocyph\CacheLayer\Cache\Adapter\ArrayCacheAdapter('atomic-upper');
    $lower = new \Infocyph\CacheLayer\Cache\Adapter\ArrayCacheAdapter('atomic-lower');
    $normal = \Infocyph\CacheLayer\Cache\Cache::tiered([$upper, $lower]);
    expect($normal->atomic())->toBeNull();
    $cache = \Infocyph\CacheLayer\Cache\Cache::tiered([$upper, $lower], authoritativeOnly: true);
    $atomic = $cache->atomic() ?? throw new \RuntimeException('Atomic authority required.');
    expect($atomic->setIfAbsent('key', 1))->toBeTrue()
        ->and($atomic->compareAndSet('key', 1, 2))->toBeTrue()
        ->and($cache->get('key'))->toBe(2)
        ->and($atomic->getAndDelete('key'))->toBe(2)
        ->and($cache->has('key'))->toBeFalse();
});

test('tiered reads do not promote a lower-tier hit overtaken by invalidation', function (bool $bulk, bool $tag): void {
    $upper = new ArrayCacheAdapter('tiered-promotion-race');
    $lower = new ArrayCacheAdapter('tiered-promotion-race');
    $cache = Cache::tiered([$upper, $lower], options: new CacheOptions(allowObjects: true));
    expect($lower->save($lower->createItem('item')->set(new PausingArrayCacheValue(pauseOnRead: true))))->toBeTrue();
    $reader = new Fiber(fn(): mixed => $bulk ? $cache->getMultiple(['item']) : $cache->get('item'));
    $reader->start();
    expect($reader->isSuspended())->toBeTrue()
        ->and($tag ? $cache->invalidateTag('group') : $cache->delete('item'))->toBeTrue();
    $reader->resume();

    $stored = new ReflectionProperty($upper, 'store');
    expect($stored->getValue($upper))->toBe([]);
})->with([[false, false], [true, false], [false, true], [true, true]]);

test('tiered promotion overtaken by a clear cannot reopen a stale upper tier', function (): void {
    $upper = new ArrayCacheAdapter('tiered-promotion-overlap');
    $lower = new ArrayCacheAdapter('tiered-promotion-overlap');
    $cache = Cache::tiered([$upper, $lower], options: new CacheOptions(allowObjects: true));
    $value = new PausingArrayCacheValue(pauseOnRead: true, pauseOnWriteAfterRead: true);
    expect($lower->save($lower->createItem('item')->set($value)))->toBeTrue();

    $reader = new Fiber(fn(): mixed => $cache->get('item'));
    $reader->start();
    expect($reader->isSuspended())->toBeTrue();
    $reader->resume();
    expect($reader->isSuspended())->toBeTrue()
        ->and($cache->clear())->toBeTrue();
    $reader->resume();

    expect($upper->save($upper->createItem('item')->set('stale upper value')))->toBeTrue()
        ->and($cache->get('item', 'miss'))->toBe('miss')
        ->and($cache->clear())->toBeTrue()
        ->and($upper->save($upper->createItem('item')->set('fresh upper value')))->toBeTrue()
        ->and($cache->get('item'))->toBe('fresh upper value');
});

test('tiered promotion admits single and bulk lower hits by logical key', function (): void {
    $upper = new ArrayCacheAdapter('promotion-admission-upper');
    $lower = new ArrayCacheAdapter('promotion-admission-authority');
    $cache = Cache::tiered([$upper, $lower], promoteKey: static fn(string $key): bool => str_starts_with($key, 'shared.'));
    $authority = new Cache($lower, namespace: 'tiered');
    expect($authority->setMultiple(['shared.single' => 1, 'private.single' => 2, 'shared.bulk' => 3, 'private.bulk' => null]))
        ->toBeTrue()
        ->and($cache->get('private.single'))->toBe(2)
        ->and($cache->get('shared.single'))->toBe(1)
        ->and($cache->getMultiple(['private.bulk', 'shared.bulk'], 'missing'))->toBe(['private.bulk' => null, 'shared.bulk' => 3])
        ->and($upper->hasItem('private.single'))->toBeFalse()
        ->and($upper->hasItem('private.bulk'))->toBeFalse()
        ->and($upper->hasItem('shared.single'))->toBeTrue()
        ->and($upper->hasItem('shared.bulk'))->toBeTrue();
});

test('tiered promotion skips stale selection after a synchronous or suspended mutation', function (bool $suspend): void {
    $upper = new ArrayCacheAdapter('promotion-selection-upper');
    $lower = new ArrayCacheAdapter('promotion-selection-authority');
    $cache = Cache::nullStore();
    $cache = Cache::tiered([$upper, $lower], promoteKey: static function () use (&$cache, $suspend): bool {
        if ($suspend) {
            Fiber::suspend();
        } else {
            expect($cache->delete('value'))->toBeTrue();
        }

        return true;
    });
    $authority = new Cache($lower, namespace: 'tiered');
    expect($authority->set('value', 'old'))->toBeTrue();

    if ($suspend) {
        $read = new Fiber(fn(): mixed => $cache->get('value'));
        $read->start();
        expect($read->isSuspended())->toBeTrue()
            ->and($cache->delete('value'))->toBeTrue();
        $read->resume();
        expect($read->getReturn())->toBe('old');
    } else {
        expect($cache->get('value'))->toBe('old');
    }

    expect($upper->hasItem('value'))->toBeFalse()
        ->and($cache->get('value', 'miss'))->toBe('miss');
})->with([false, true]);

test('tiered promotion permits a reentrant lower read without invoking admission recursively', function (): void {
    $upper = new ArrayCacheAdapter('promotion-reentrant-upper');
    $lower = new ArrayCacheAdapter('promotion-reentrant-authority');
    $cache = Cache::nullStore();
    $calls = [];
    $cache = Cache::tiered([$upper, $lower], promoteKey: static function (string $key) use (&$cache, &$calls): bool {
        $calls[] = $key;
        expect($cache->get('inner'))->toBe('inner value');

        return true;
    });
    $authority = new Cache($lower, namespace: 'tiered');
    expect($authority->setMultiple(['outer' => 'outer value', 'inner' => 'inner value']))->toBeTrue()
        ->and($cache->get('outer'))->toBe('outer value')
        ->and($upper->hasItem('outer'))->toBeTrue()
        ->and($upper->hasItem('inner'))->toBeFalse()
        ->and($calls)->toBe(['outer']);
});

test('reconciliation overtaking a suspended promotion leaves later reads on the authority', function (): void {
    $upper = new ArrayCacheAdapter('recovery-promotion-upper');
    $authority = new ArrayCacheAdapter('recovery-promotion-authority');
    $cache = Cache::tiered([$upper, $authority], options: new CacheOptions(allowObjects: true));
    $stale = new PausingArrayCacheValue(pauseOnRead: true, pauseOnWriteAfterRead: true);
    expect($authority->save($authority->createItem('item')->set($stale)))->toBeTrue();

    $reader = new Fiber(fn(): mixed => $cache->get('item'));
    $reader->start();
    expect($reader->isSuspended())->toBeTrue();
    $reader->resume();
    expect($reader->isSuspended())->toBeTrue();

    $cache->bypassUpperTierReads();
    expect($authority->save($authority->createItem('item')->set('current')))->toBeTrue()
        ->and($cache->reconcileUpperTiers())->toBeTrue()
        ->and($cache->get('item'))->toBe('current');
    $reader->resume();

    expect($cache->getMultiple(['item']))->toBe(['item' => 'current'])
        ->and($cache->reconcileUpperTiers())->toBeTrue()
        ->and($upper->getItem('item')->isHit())->toBeFalse()
        ->and($authority->getItem('item')->get())->toBe('current');
});
