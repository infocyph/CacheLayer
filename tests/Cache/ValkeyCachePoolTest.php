<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache;

use Infocyph\CacheLayer\Cache\AtomicCacheInterface;
use Redis;
use RuntimeException;
use Throwable;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Counter\AtomicCounters;
use Infocyph\CacheLayer\Counter\Exception\AtomicCounterException;
use Infocyph\CacheLayer\Tests\Support\AtomicCounterProcessProbe;

if (! class_exists(Redis::class)) {
    throw new RuntimeException('phpredis is required for the configured Valkey test matrix.');
}

$valkeyHost = \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('IC_VALKEY_HOST') ?? \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('CACHELAYER_VALKEY_HOST') ?? \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('IC_REDIS_HOST') ?? \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('CACHELAYER_REDIS_HOST') ?? '127.0.0.1';
$valkeyPort = (int) (\Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('IC_VALKEY_PORT') ?? \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('CACHELAYER_VALKEY_PORT') ?? \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('IC_REDIS_PORT') ?? \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('CACHELAYER_REDIS_PORT') ?? '6379');
$valkeyPassword = \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('IC_VALKEY_PASSWORD') ?? \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('CACHELAYER_VALKEY_PASSWORD') ?? \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('IC_REDIS_PASSWORD') ?? \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('CACHELAYER_REDIS_PASSWORD') ?? '';

try {
    $probe = new Redis;
    $probe->connect($valkeyHost, $valkeyPort, 0.5);
    if ($valkeyPassword !== '') {
        $probe->auth($valkeyPassword);
    }
    $probe->ping();
} catch (Throwable $failure) {
    throw new RuntimeException('Valkey service is required for the configured cache test matrix.', 0, $failure);
}

$valkeyFixtureCache = Cache::nullStore();
$valkeyFixtureValkeyClient = new Redis();

beforeEach(function () use ($valkeyHost, $valkeyPort, $valkeyPassword, &$valkeyFixtureCache, &$valkeyFixtureValkeyClient): void {
    $client = new Redis;
    $client->connect($valkeyHost, $valkeyPort);
    if ($valkeyPassword !== '') {
        $client->auth($valkeyPassword);
    }
    $client->flushDB();

    $valkeyFixtureValkeyClient = $client;
    $valkeyFixtureCache = Cache::valkey(
        'valkey-tests',
        sprintf('valkey://%s:%d', $valkeyHost, $valkeyPort),
        $client,
    );
});

afterEach(function () use (&$valkeyFixtureCache): void {
    $valkeyFixtureCache->clear();
});

test('valkey adapter stores and retrieves values', function () use (&$valkeyFixtureCache): void {
    expect($valkeyFixtureCache->set('foo', 'bar'))->toBeTrue()
        ->and($valkeyFixtureCache->get('foo'))->toBe('bar');
});

test('Valkey can use native script caching for atomic operations', function () use (&$valkeyFixtureValkeyClient): void {
    $cache = Cache::valkey('valkey-tests', client: $valkeyFixtureValkeyClient, options: new CacheOptions(redisScriptCache: true));
    $atomic = $cache->atomic() ?? throw new RuntimeException('Expected Valkey atomic capability.');
    $exchange = $cache->atomicExchange() ?? throw new RuntimeException('Expected Valkey exchange capability.');

    expect($atomic->setIfAbsent('entry', 'old'))->toBeTrue()
        ->and($atomic->compareAndSet('entry', 'old', 'new'))->toBeTrue()
        ->and($atomic->getAndDelete('entry'))->toBe('new')
        ->and($atomic->getAndDelete('entry', 'missing'))->toBe('missing')
        ->and($exchange->getAndSet('entry', 'initial', 60, 'missing'))->toBe('missing')
        ->and($exchange->getAndSet('entry', 'replacement', 60, 'missing'))->toBe('initial')
        ->and($exchange->compareAndDelete('entry', 'initial'))->toBeFalse()
        ->and($exchange->compareAndDelete('entry', 'replacement'))->toBeTrue()
        ->and($cache->setTagged('tagged', 'value', ['alpha', 'beta']))->toBeTrue()
        ->and($cache->get('tagged'))->toBe('value')
        ->and($cache->invalidateTag('beta'))->toBeTrue()
        ->and($cache->has('tagged'))->toBeFalse();
});

test('Valkey inherits bounded expiring write pipelines', function () use (&$valkeyFixtureValkeyClient): void {
    $cache = Cache::valkey('valkey-tests', client: $valkeyFixtureValkeyClient, options: new CacheOptions(redisPipelineChunkSize: 2));
    $entries = ['one' => 1, 'two' => null, 'three' => false, 'four' => 4, 'five' => 5];

    expect($cache->setMultiple($entries, 30))->toBeTrue()
        ->and($cache->getMultiple(array_keys($entries)))->toBe($entries)
        ->and($cache->has('two'))->toBeTrue();
});

test('valkey adapter supports remember lock path', function () use (&$valkeyFixtureCache): void {
    $runs = 0;

    $v1 = $valkeyFixtureCache->remember('once', function () use (&$runs): string {
        ++$runs;

        return 'value';
    }, 30);
    $v2 = $valkeyFixtureCache->remember('once', fn (): string => 'new-value');

    expect($v1)->toBe('value')
        ->and($v2)->toBe('value')
        ->and($runs)->toBe(1);
});

test('valkey exposes Redis-compatible atomic capability', function () use (&$valkeyFixtureCache): void {
    $atomic = $valkeyFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    expect($atomic->setIfAbsent('claim', 'first', 30))->toBeTrue()
        ->and($atomic->setIfAbsent('claim', 'second', 30))->toBeFalse()
        ->and($atomic->getAndDelete('claim', 'missing'))->toBe('first')
        ->and($atomic->getAndDelete('claim', 'missing'))->toBe('missing');
});

test('valkey atomic compare-and-set is strict and rejects tagged state', function () use (&$valkeyFixtureCache): void {
    $atomic = $valkeyFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $valkeyFixtureCache->set('cas', 1, 30);

    expect($atomic->compareAndSet('cas', '1', 2, 30))->toBeFalse()
        ->and($atomic->compareAndSet('cas', 1, 2, 30))->toBeTrue()
        ->and($atomic->compareAndSet('cas', 1, 3, 30))->toBeFalse()
        ->and($valkeyFixtureCache->get('cas'))->toBe(2);

    $valkeyFixtureCache->setTagged('tagged', 'v1', ['group'], 30);

    expect($atomic->compareAndSet('tagged', 'v1', 'v2', 30))->toBeFalse()
        ->and($valkeyFixtureCache->get('tagged'))->toBe('v1');
});

test('valkey atomic compare-and-set replacement honors ttl', function () use (&$valkeyFixtureCache): void {
    $atomic = $valkeyFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $valkeyFixtureCache->set('cas-ttl', 'v1', 30);

    expect($atomic->compareAndSet('cas-ttl', 'v1', 'v2', 1))->toBeTrue();
    usleep(2_000_000);

    expect($valkeyFixtureCache->get('cas-ttl'))->toBeNull();
});

test('valkey atomic ttl permits a later claim', function () use (&$valkeyFixtureCache): void {
    $atomic = $valkeyFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    expect($atomic->setIfAbsent('claim', 'first', 1))->toBeTrue();
    usleep(2_000_000);

    expect($atomic->setIfAbsent('claim', 'second', 30))->toBeTrue()
        ->and($valkeyFixtureCache->get('claim'))->toBe('second');
});


test('Valkey atomic counters stay isolated from cache clear and preserve exact integers', function () use (&$valkeyFixtureCache, &$valkeyFixtureValkeyClient): void {
    $counters = AtomicCounters::valkey('valkey-tests', client: $valkeyFixtureValkeyClient);
    $large = 9_007_199_254_740_993;
    $first = $counters->increment('window', $large, 30);
    $physical = 'cachelayer:counter:valkey-tests:window';
    $ttlBefore = $valkeyFixtureValkeyClient->ttl($physical);
    $later = $counters->decrement('window', 2, 30);
    $ttlAfter = $valkeyFixtureValkeyClient->ttl($physical);
    if (!is_int($ttlBefore) || !is_int($ttlAfter)) {
        throw new RuntimeException('Valkey did not return the counter TTL.');
    }

    expect($first->value)->toBe($large)
        ->and($first->initialized)->toBeTrue()
        ->and($later->value)->toBe($large - 2)
        ->and($later->initialized)->toBeFalse()
        ->and($ttlAfter)->toBeGreaterThan(0)
        ->and($ttlAfter)->toBeLessThanOrEqual($ttlBefore)
        ->and($valkeyFixtureCache->set('ordinary', 'value'))->toBeTrue()
        ->and($valkeyFixtureCache->clear())->toBeTrue()
        ->and($counters->get('window'))->toBe($large - 2);

    $valkeyFixtureValkeyClient->set('cachelayer:counter:valkey-tests:invalid', '9223372036854775808');
    expect(fn () => $counters->get('invalid'))->toThrow(AtomicCounterException::class)
        ->and(fn () => $counters->decrement('invalid-ttl', ttlSeconds: PHP_INT_MAX))->toThrow(AtomicCounterException::class)
        ->and($counters->get('invalid-ttl'))->toBeNull();
});

test('Valkey atomic counter initialization has exactly one winner under contention', function () use ($valkeyHost, $valkeyPort, $valkeyPassword, &$valkeyFixtureValkeyClient): void {
    $counters = AtomicCounters::valkey('valkey-tests', client: $valkeyFixtureValkeyClient);
    $wins = AtomicCounterProcessProbe::initializedWinners(
        'valkey',
        $valkeyHost,
        $valkeyPort,
        $valkeyPassword,
        'valkey-tests',
        'contended-counter',
    );

    expect($wins)->toBe(1)
        ->and($counters->get('contended-counter'))->toBe(8);
});


test('Valkey atomic counters expire fixed windows', function () use (&$valkeyFixtureValkeyClient): void {
    $counters = AtomicCounters::valkey('valkey-tests', client: $valkeyFixtureValkeyClient);

    expect($counters->increment('short-window', 1, 1)->initialized)->toBeTrue()
        ->and($counters->get('short-window'))->toBe(1);
    usleep(2_000_000);

    expect($counters->get('short-window'))->toBeNull();
});


test('Valkey atomic consume discards deferred overlays without resurrection', function () use (&$valkeyFixtureCache): void {
    $atomic = $valkeyFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    expect($valkeyFixtureCache->set('deferred-consume', 'stored'))->toBeTrue()
        ->and($valkeyFixtureCache->saveDeferred($valkeyFixtureCache->getItem('deferred-consume')->set('pending')))->toBeTrue()
        ->and($atomic->getAndDelete('deferred-consume', 'missing'))->toBe('stored')
        ->and($atomic->getAndDelete('deferred-consume', 'missing'))->toBe('missing')
        ->and($valkeyFixtureCache->commit())->toBeTrue()
        ->and($valkeyFixtureCache->get('deferred-consume'))->toBeNull();
});


test('Valkey clear in boundary namespace preserves counter and lock domains', function () use (&$valkeyFixtureValkeyClient): void {
    $cache = Cache::valkey('cachelayer', client: $valkeyFixtureValkeyClient);
    $counters = AtomicCounters::valkey('audit-counter', client: $valkeyFixtureValkeyClient);
    $locks = new \Infocyph\CacheLayer\Cache\Lock\RedisLockProvider($valkeyFixtureValkeyClient);

    expect($cache->set('ordinary', 'value'))->toBeTrue()
        ->and($counters->increment('window', 5, 30)->value)->toBe(5);

    $held = $locks->acquire('boundary-lock', 0.0, 30.0)
        ?? throw new RuntimeException('Unable to acquire test lock.');
    expect($held->leaseSeconds)->toBe(30.0);

    expect($cache->clear())->toBeTrue()
        ->and($cache->get('ordinary'))->toBeNull()
        ->and($counters->get('window'))->toBe(5)
        ->and($locks->acquire('boundary-lock', 0.0, 30.0))->toBeNull();

    expect($locks->refresh($held, 30.0))->toBeTrue()
        ->and($valkeyFixtureValkeyClient->pExpire($held->key, 0))->toBeTrue();
    $replacement = $locks->acquire('boundary-lock', 0.0, 30.0);
    $replacement ??= throw new RuntimeException('Unable to replace the expired test lock.');
    try {
        $locks->release($held);
        expect($locks->refresh($held, 30.0))->toBeFalse()
            ->and($locks->refresh($replacement, 30.0))->toBeTrue();
    } finally {
        $locks->release($replacement);
    }
});
