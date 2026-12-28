<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache;

use Fiber;
use Infocyph\CacheLayer\Cache\Adapter\WeakMapCacheAdapter;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Tests\Cache\Support\PausingArrayCacheValue;
use ReflectionProperty;
use RuntimeException;
use stdClass;

$weakmapFixtureCache = Cache::nullStore();

beforeEach(function () use (&$weakmapFixtureCache): void {
    $weakmapFixtureCache = Cache::weakMap('weak-tests', new CacheOptions(allowObjects: true));
});

test('weak map adapter stores scalar values', function () use (&$weakmapFixtureCache): void {
    $weakmapFixtureCache->set('a', 123);

    expect($weakmapFixtureCache->get('a'))->toBe(123)
        ->and($weakmapFixtureCache->hasItem('a'))->toBeTrue();
});

test('weak map adapter returns same object while strongly referenced', function () use (&$weakmapFixtureCache): void {
    $obj = new stdClass;
    $obj->name = 'cache-object';

    $weakmapFixtureCache->set('obj', $obj);
    $restored = $weakmapFixtureCache->get('obj');
    assert($restored instanceof stdClass);

    expect($restored)->toBe($obj)
        ->and($restored->name)->toBe('cache-object');
});

test('weak map prunes collected entries across bounded batches of unrelated operations', function (): void {
    $adapter = new WeakMapCacheAdapter('weak-sweep');
    $cache = new Cache($adapter, options: new CacheOptions(allowObjects: true));
    $live = new stdClass;
    $objects = [];
    foreach (range(1, 64) as $index) {
        $objects['object.' . $index] = new stdClass;
    }
    expect($cache->setMultiple(['live' => $live, ...$objects]))->toBeTrue();
    unset($objects);

    $refs = new ReflectionProperty($adapter, 'weakRefs');
    foreach (range(1, 8) as $operation) {
        $cache->get('missing.' . $operation);
    }
    $remaining = $refs->getValue($adapter);
    if (!is_array($remaining)) {
        throw new RuntimeException('Expected weak reference storage.');
    }
    expect(count($remaining))->toBeGreaterThanOrEqual(49)
        ->toBeLessThan(65);
    expect($cache->getItem('object.64')->isHit())->toBeFalse();
    expect(iterator_to_array($cache->getMultiple(['object.63', 'live'])))
        ->toBe(['object.63' => null, 'live' => $live]);

    foreach (range(1, 96) as $operation) {
        $cache->get('missing.' . $operation);
    }
    expect($refs->getValue($adapter))->toHaveCount(1)
        ->and($cache->get('live'))->toBe($live);
});

test('weak map sweeps collected references during new-object writes', function (): void {
    $adapter = new WeakMapCacheAdapter('weak-writes');
    $cache = new Cache($adapter, options: new CacheOptions(allowObjects: true));
    foreach (range(1, 512) as $index) {
        if (!$cache->set('object.' . $index, new stdClass)) {
            throw new RuntimeException('Failed to write a weak reference.');
        }
    }

    $remaining = new ReflectionProperty($adapter, 'weakRefs')->getValue($adapter);
    if (!is_array($remaining)) {
        throw new RuntimeException('Expected weak reference storage.');
    }
    expect(count($remaining))->toBeLessThanOrEqual(16);
});

test('weak map preserves the old object when replacement encoding fails', function () use (&$weakmapFixtureCache): void {
    $object = new stdClass();
    expect($weakmapFixtureCache->set('record', $object))->toBeTrue();
    $unsupported = ['nested' => fn(): int => 1];

    expect($weakmapFixtureCache->set('record', $unsupported))->toBeFalse()
        ->and($weakmapFixtureCache->get('record'))->toBe($object);
});

test('weak map atomics honor tag changes for both encoded and weak values', function () use (&$weakmapFixtureCache): void {
    $atomic = $weakmapFixtureCache->atomic() ?? throw new RuntimeException('Expected atomic capability.');
    $object = new stdClass();
    expect($weakmapFixtureCache->setTagged('encoded', 'previous', ['group']))->toBeTrue()
        ->and($weakmapFixtureCache->setTagged('weak', $object, ['group']))->toBeTrue()
        ->and($weakmapFixtureCache->invalidateTag('group'))->toBeTrue()
        ->and($atomic->compareAndSet('encoded', 'previous', 'new'))->toBeFalse()
        ->and($atomic->getAndDelete('encoded', 'missing'))->toBe('missing')
        ->and($atomic->getAndDelete('weak', 'missing'))->toBe('missing')
        ->and($atomic->setIfAbsent('encoded', 'new'))->toBeTrue()
        ->and($atomic->getAndDelete('encoded'))->toBe('new');
});

test('weak map atomic claims and consumption preserve mutations during codec callbacks', function () use (&$weakmapFixtureCache): void {
    $atomic = $weakmapFixtureCache->atomic() ?? throw new RuntimeException('Expected atomic capability.');
    $value = [new PausingArrayCacheValue()];
    $claim = new Fiber(fn(): bool => $atomic->setIfAbsent('contended', $value));
    $claim->start();
    expect($claim->isSuspended())->toBeTrue()
        ->and($weakmapFixtureCache->set('contended', 'peer'))->toBeTrue();
    $claim->resume();
    expect($claim->getReturn())->toBeFalse()
        ->and($weakmapFixtureCache->get('contended'))->toBe('peer');

    expect($weakmapFixtureCache->set('consume', [new PausingArrayCacheValue(pauseOnRead: true)]))->toBeTrue();
    $consume = new Fiber(fn(): mixed => $atomic->getAndDelete('consume', 'missing'));
    $consume->start();
    expect($consume->isSuspended())->toBeTrue()
        ->and($weakmapFixtureCache->set('consume', 'replacement'))->toBeTrue();
    $consume->resume();
    expect($consume->getReturn())->toBe('missing')
        ->and($weakmapFixtureCache->get('consume'))->toBe('replacement');

    expect($weakmapFixtureCache->setTagged('compare', 'previous', ['group']))->toBeTrue();
    $compare = new Fiber(fn(): bool => $atomic->compareAndSet('compare', 'previous', $value));
    $compare->start();
    expect($compare->isSuspended())->toBeTrue()
        ->and($weakmapFixtureCache->invalidateTag('group'))->toBeTrue();
    $compare->resume();
    expect($compare->getReturn())->toBeFalse()
        ->and($weakmapFixtureCache->get('compare'))->toBeNull();
});

test('weak map storage does not advertise authentication authority', function (): void {
    $cache = Cache::weakMap('weak-auth', new CacheOptions(integrityKey: random_bytes(32), failOpen: false));

    expect($cache->isAuthoritative())->toBeFalse()
        ->and($cache->authenticationStateLock())->toBeNull();
});
