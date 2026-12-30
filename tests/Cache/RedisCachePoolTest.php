<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache;

/**
 * tests/RedisCachePoolTest.php
 *
 * Executes the same behavioural checks as the File/APCu/Memcache/SQLite
 * suites, but against the Redis adapter.  The suite self-skips when:
 *   • phpredis extension is not loaded, or
 *   • no Redis server answers at 127.0.0.1:6379.
 */

use Infocyph\CacheLayer\Cache\AtomicCacheInterface;
use Closure;
use Fiber;
use InvalidArgumentException;
use Redis;
use RuntimeException;
use Throwable;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Counter\AtomicCounters;
use Infocyph\CacheLayer\Counter\Exception\AtomicCounterException;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Infocyph\CacheLayer\Support\RedisValueGuard;
use Infocyph\CacheLayer\Tests\Cache\Support\PausingArrayCacheValue;
use Infocyph\CacheLayer\Tests\Support\AtomicCounterProcessProbe;

/* ── skip whole file when Redis unavailable ───────────────────────── */
if (! class_exists(Redis::class)) {
    throw new RuntimeException('phpredis is required for the configured cache test matrix.');
}

$redisHost = \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('IC_REDIS_HOST') ?? \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('CACHELAYER_REDIS_HOST') ?? '127.0.0.1';
$redisPort = (int) (\Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('IC_REDIS_PORT') ?? \Infocyph\CacheLayer\Tests\Support\CacheFixture::environment('CACHELAYER_REDIS_PORT') ?? '6379');
$redisPassword = getenv('IC_REDIS_PASSWORD');
if ($redisPassword === false) {
    $redisPassword = getenv('IC_SERVICE_PASSWORD');
}
if ($redisPassword === false) {
    $redisPassword = getenv('CACHELAYER_REDIS_PASSWORD');
}
if ($redisPassword === false) {
    $redisPassword = '';
}

try {
    $probe = new Redis;
    $probe->connect($redisHost, $redisPort, 0.5);
    if ($redisPassword !== '') {
        $probe->auth($redisPassword);
    }
    $probe->ping();
} catch (Throwable $failure) {
    throw new RuntimeException('Redis service is required for the configured cache test matrix.', 0, $failure);
}

$finishForkedTest = static function (bool $success): never {
    pcntl_exec('/bin/sh', ['-c', $success ? 'true' : 'false']);

    throw new RuntimeException('Unable to terminate forked Redis test process.');
};

/* ── bootstrap / teardown ────────────────────────────────────────── */
$redisFixtureCache = Cache::nullStore();
$redisFixtureRedisClient = new Redis();

beforeEach(function () use ($redisHost, $redisPort, $redisPassword, &$redisFixtureCache, &$redisFixtureRedisClient): void {
    $client = new Redis;
    $client->connect($redisHost, $redisPort);
    if ($redisPassword !== '') {
        $client->auth($redisPassword);
    }
    $client->flushDB();                               // fresh DB 0

    $redisFixtureRedisClient = $client;
    $redisFixtureCache = Cache::redis(
        'tests',
        sprintf('redis://%s:%d', $redisHost, $redisPort),
        $client,
        new CacheOptions(allowClosures: true),
    );
});

afterEach(function () use (&$redisFixtureCache): void {
    $redisFixtureCache->clear();
});

/* ── 1. convenience set()/get() ───────────────────────────────────── */
test('Redis set()/get()', function () use (&$redisFixtureCache): void {
    expect($redisFixtureCache->get('none'))->toBeNull()
        ->and($redisFixtureCache->set('foo', 'bar'))->toBeTrue()
        ->and($redisFixtureCache->get('foo'))->toBe('bar');
});

/* ─── PSR-16 get($key, $default) ───────────────────────────────── */
test('get returns default when key missing (redis)', function () use (&$redisFixtureCache): void {
    expect($redisFixtureCache->get('nobody', 'dflt'))->toBe('dflt');

    $default = static fn(): string => 'xyz';
    expect($redisFixtureCache->get('dynamic', $default))->toBe($default)
        ->and($redisFixtureCache->has('dynamic'))->toBeFalse();
});

test('get throws for invalid key (redis)', function () use (&$redisFixtureCache): void {
    expect(fn (): mixed => $redisFixtureCache->get('bad key', 'v'))
        ->toThrow(CacheInvalidArgumentException::class);
});

/* ── 2. PSR-6 behaviour ─────────────────────────────────────────── */
test('getItem()/save() (redis)', function () use (&$redisFixtureCache): void {
    $it = \Infocyph\CacheLayer\Tests\Support\CacheFixture::item($redisFixtureCache, 'psr');
    expect($it->isHit())->toBeFalse();

    $it->set(777)->save();
    expect($redisFixtureCache->getItem('psr')->get())->toBe(777);
});

/* ── 3. deferred queue ──────────────────────────────────────────── */
test('saveDeferred() & commit() (redis)', function () use (&$redisFixtureCache): void {
    \Infocyph\CacheLayer\Tests\Support\CacheFixture::item($redisFixtureCache, 'a')->set('A')->saveDeferred();
    expect($redisFixtureCache->get('a'))->toBe('A');

    $redisFixtureCache->commit();
    expect($redisFixtureCache->get('a'))->toBe('A');
});

/* ── 4. ArrayAccess ─────────────────────────────────────────────── */
test('ArrayAccess (redis)', function () use (&$redisFixtureCache): void {
    $redisFixtureCache['k'] = 12;
    expect($redisFixtureCache['k'])->toBe(12)
        ->and((new \ReflectionClass($redisFixtureCache))->hasMethod('__get'))->toBeFalse();
});

/* ── 6. TTL expiration ─────────────────────────────────────────── */
test('expiration honours TTL (redis)', function () use (&$redisFixtureCache): void {
    \Infocyph\CacheLayer\Tests\Support\CacheFixture::item($redisFixtureCache, 'ttl')->set('x')->expiresAfter(1)->save();
    usleep(2_000_000);
    expect($redisFixtureCache->hasItem('ttl'))->toBeFalse();
});

/* ── 7. closure round-trip ──────────────────────────────────────── */
test('closure persists in redis', function () use (&$redisFixtureCache): void {
    $double = fn (int $n): int => $n * 2;
    \Infocyph\CacheLayer\Tests\Support\CacheFixture::item($redisFixtureCache, 'cb')->set($double)->save();
    $fn = $redisFixtureCache->getItem('cb')->get();
    assert($fn instanceof Closure);
    expect($fn(5))->toBe(10);
});

/* ── 9. invalid key guard ───────────────────────────────────────── */
test('invalid key throws (redis)', function () use (&$redisFixtureCache): void {
    expect(fn () => $redisFixtureCache->set('bad key', 'v'))
        ->toThrow(InvalidArgumentException::class);
});

/* ── 10. clear wipes namespace ----------------------------------- */
test('clear() wipes entries (redis)', function () use (&$redisFixtureCache): void {
    $redisFixtureCache->set('z', 9);
    $redisFixtureCache->clear();
    expect($redisFixtureCache->hasItem('z'))->toBeFalse();
});

test('Redis adapter multiFetch()', function () use (&$redisFixtureCache): void {
    $redisFixtureCache->set('r1', 10);
    $redisFixtureCache->set('r2', 20);

    $items = iterator_to_array($redisFixtureCache->getItems(['r1', 'r2', 'none']));

    expect($items['r1']->get())->toBe(10)
        ->and($items['r2']->get())->toBe(20)
        ->and($items['none']->isHit())->toBeFalse();
});

test('Redis exposes native atomic cache capability', function () use (&$redisFixtureCache): void {
    expect($redisFixtureCache->atomic())->toBeInstanceOf(AtomicCacheInterface::class);
});

test('Redis setIfAbsent is conditional and TTL-aware', function () use (&$redisFixtureCache): void {
    $atomic = $redisFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    expect($atomic->setIfAbsent('claim', 'first', 1))->toBeTrue()
        ->and($atomic->setIfAbsent('claim', 'second', 30))->toBeFalse()
        ->and($redisFixtureCache->get('claim'))->toBe('first');

    usleep(2_000_000);

    expect($atomic->setIfAbsent('claim', 'after-expiry', 30))->toBeTrue()
        ->and($redisFixtureCache->get('claim'))->toBe('after-expiry');
});

test('Redis batches cold tag initialization and preserves a generation created before the script', function () use (&$redisFixtureRedisClient): void {
    $adapter = new \Infocyph\CacheLayer\Cache\Adapter\RedisCacheAdapter('cold-tags', client: $redisFixtureRedisClient);
    $cache = new Cache($adapter, options: new CacheOptions(failOpen: false, redisScriptCache: true));
    $tags = array_map(static fn(int $index): string => (string) $index, range(0, 300));

    expect($cache->setTagged('record', 'value', $tags))->toBeTrue()
        ->and($cache->setTagged('warm', 'value', $tags))->toBeTrue();
    $item = \Infocyph\CacheLayer\Tests\Support\CacheFixture::item($cache, 'record');
    expect($item->getTagGenerations())->toHaveCount(301)
        ->and($cache->invalidateTag('128'))->toBeTrue()
        ->and($cache->getMultiple(['record', 'warm']))->toBe(['record' => null, 'warm' => null]);

    $winner = bin2hex(random_bytes(16));
    expect($redisFixtureRedisClient->set('cold-tags:m:tag:existing', $winner))->toBeTrue();
    // A peer can publish a generation after the initial batch read but before initialization.
    $initialize = new \ReflectionMethod($adapter, 'initializeMissingTagBatches');
    expect($initialize->invoke($adapter, ['existing', 'fresh']))->toMatchArray(['existing' => $winner])
        ->and($redisFixtureRedisClient->get('cold-tags:m:tag:existing'))->toBe($winner);
});

test('Redis setIfAbsent can replace a stale tagged physical record', function () use (&$redisFixtureCache): void {
    $atomic = $redisFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $redisFixtureCache->setTagged('claim', 'stale', ['group']);
    $redisFixtureCache->invalidateTag('group');

    expect($atomic->setIfAbsent('claim', 'fresh', 30))->toBeTrue()
        ->and($redisFixtureCache->get('claim'))->toBe('fresh');
});

test('Redis compareAndSet strictly replaces one live untagged value', function () use (&$redisFixtureCache): void {
    $atomic = $redisFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $redisFixtureCache->set('version', 1, 30);

    expect($atomic->compareAndSet('version', '1', 2, 30))->toBeFalse()
        ->and($atomic->compareAndSet('version', 1, 2, 30))->toBeTrue()
        ->and($redisFixtureCache->get('version'))->toBe(2)
        ->and($atomic->compareAndSet('version', 1, 3, 30))->toBeFalse();
});

test('Redis compareAndSet can refresh the TTL of the same untagged value', function () use (&$redisFixtureCache, &$redisFixtureRedisClient): void {
    $atomic = $redisFixtureCache->atomic() ?? throw new RuntimeException('The test requires atomic cache capability.');
    $physical = 'tests:d:ttl-refresh';
    expect($redisFixtureCache->set('ttl-refresh', null, 15))->toBeTrue()
        ->and($atomic->compareAndSet('ttl-refresh', false, false, 90))->toBeFalse()
        ->and($redisFixtureRedisClient->ttl($physical))->toBeLessThanOrEqual(15)
        ->and($atomic->compareAndSet('ttl-refresh', null, null, 90))->toBeTrue()
        ->and($redisFixtureRedisClient->ttl($physical))->toBeGreaterThan(15)
        ->and($redisFixtureCache->get('ttl-refresh', 'missing'))->toBeNull()
        ->and($atomic->compareAndSet('missing', null, null, 90))->toBeFalse();
});

test('Redis exchange preserves strict values, expiration and deferred state', function () use (&$redisFixtureCache): void {
    $exchange = $redisFixtureCache->atomicExchange() ?? throw new RuntimeException('Expected Redis exchange capability.');
    expect(Cache::memory()->atomicExchange())->toBeNull()
        ->and($exchange->getAndSet('exchange', null, 60, 'missing'))->toBe('missing')
        ->and($exchange->compareAndDelete('exchange', false))->toBeFalse()
        ->and($exchange->getAndSet('exchange', 'stored', 60, 'missing'))->toBeNull()
        ->and($exchange->getAndSet('exchange', 'ignored', 0, 'skipped'))->toBe('skipped')
        ->and($redisFixtureCache->saveDeferred($redisFixtureCache->getItem('exchange')->set('deferred')))->toBeTrue()
        ->and($exchange->getAndSet('exchange', 'new', 60))->toBe('stored')
        ->and($redisFixtureCache->commit())->toBeTrue()
        ->and($redisFixtureCache->get('exchange'))->toBe('new')
        ->and($exchange->compareAndDelete('exchange', 'old'))->toBeFalse()
        ->and($exchange->compareAndDelete('exchange', 'new'))->toBeTrue()
        ->and($exchange->compareAndDelete('exchange', 'new'))->toBeFalse()
        ->and($redisFixtureCache->has('exchange'))->toBeFalse();
});

test('strict Redis exchange preserves rejected records and live tagged records', function () use (&$redisFixtureRedisClient): void {
    $cache = Cache::redis('exchange-signed', client: $redisFixtureRedisClient, options: new CacheOptions(
        integrityKey: random_bytes(32),
        failOpen: false,
    ));
    $exchange = $cache->atomicExchange() ?? throw new RuntimeException('Expected Redis exchange capability.');
    $unsigned = (new \Infocyph\CacheLayer\Cache\Adapter\CachePayloadCodec())->encode('legacy', null);
    expect($redisFixtureRedisClient->set('exchange-signed:d:legacy', $unsigned))->toBeTrue()
        ->and(fn(): bool => $exchange->compareAndDelete('legacy', 'legacy'))->toThrow(CacheBackendException::class)
        ->and(fn(): mixed => $exchange->getAndSet('legacy', 'new'))->toThrow(CacheBackendException::class)
        ->and($redisFixtureRedisClient->get('exchange-signed:d:legacy'))->toBe($unsigned)
        ->and($cache->setTagged('tagged', 'live', ['group']))->toBeTrue()
        ->and($exchange->compareAndDelete('tagged', 'live'))->toBeFalse()
        ->and(fn(): mixed => $exchange->getAndSet('tagged', 'new'))->toThrow(CacheBackendException::class)
        ->and($cache->get('tagged'))->toBe('live');
});

test('Redis exchange detects a concurrent replacement and returns the actual previous value', function () use (&$redisFixtureRedisClient): void {
    $cache = Cache::redis('exchange-race', client: $redisFixtureRedisClient, options: new CacheOptions(
        allowObjects: true,
        failOpen: false,
    ));
    $exchange = $cache->atomicExchange() ?? throw new RuntimeException('Expected Redis exchange capability.');
    $pausing = new PausingArrayCacheValue(pauseOnRead: true);
    expect($cache->set('record', $pausing))->toBeTrue();

    $worker = new Fiber(fn(): mixed => $exchange->getAndSet('record', 'replacement'));
    $worker->start();
    expect($worker->isSuspended())->toBeTrue()
        ->and($cache->set('record', 'concurrent'))->toBeTrue();
    $worker->resume();

    expect($worker->getReturn())->toBe('concurrent')
        ->and($cache->get('record'))->toBe('replacement');
});

test('Redis compareAndSet does not claim atomic tag coordination', function () use (&$redisFixtureCache): void {
    $atomic = $redisFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $redisFixtureCache->setTagged('tagged', 'old', ['group'], 30);

    expect($atomic->compareAndSet('tagged', 'old', 'new', 30))->toBeFalse()
        ->and($redisFixtureCache->get('tagged'))->toBe('old');
});

test('Redis getAndDelete consumes one value atomically', function () use (&$redisFixtureCache): void {
    $atomic = $redisFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $redisFixtureCache->set('one-time', null, 30);

    expect($atomic->getAndDelete('one-time', 'missing'))->toBeNull()
        ->and($atomic->getAndDelete('one-time', 'missing'))->toBe('missing')
        ->and($redisFixtureCache->has('one-time'))->toBeFalse();
});

test('Redis atomic claims have one winner under process contention', function () use ($redisHost, $redisPort, $redisPassword, $finishForkedTest, &$redisFixtureCache): void {
    $atomic = $redisFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    if (!function_exists('pcntl_fork')) {
        $wins = 0;
        for ($attempt = 0; $attempt < 16; ++$attempt) {
            $wins += $atomic->setIfAbsent('contended', (string) $attempt, 30) ? 1 : 0;
        }

        expect($wins)->toBe(1);

        return;
    }

    $children = [];
    for ($worker = 0; $worker < 8; ++$worker) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $client = new Redis;
            $client->connect($redisHost, $redisPort);
            if ($redisPassword !== '') {
                $client->auth($redisPassword);
            }
            $cache = Cache::redis('tests', sprintf('redis://%s:%d', $redisHost, $redisPort), $client);
            $finishForkedTest($cache->atomic()?->setIfAbsent('contended', (string) $worker, 30) === true);
        }
        if ($pid < 0) {
            throw new RuntimeException('Unable to fork a cache contention process.');
        }
        $children[] = $pid;
    }

    $wins = 0;
    foreach ($children as $pid) {
        $wins += \Infocyph\CacheLayer\Tests\Support\CacheFixture::waitForChild($pid) === 0 ? 1 : 0;
    }

    expect($wins)->toBe(1);
});

test('Redis atomic compare and set has one winner under process contention', function () use ($redisHost, $redisPort, $redisPassword, $finishForkedTest, &$redisFixtureCache): void {
    $atomic = $redisFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $redisFixtureCache->set('cas-contended', 0, 30);

    if (!function_exists('pcntl_fork')) {
        $wins = 0;
        for ($attempt = 1; $attempt <= 16; ++$attempt) {
            $wins += $atomic->compareAndSet('cas-contended', 0, $attempt, 30) ? 1 : 0;
        }

        expect($wins)->toBe(1);

        return;
    }

    $children = [];
    for ($worker = 1; $worker <= 8; ++$worker) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $client = new Redis;
            $client->connect($redisHost, $redisPort);
            if ($redisPassword !== '') {
                $client->auth($redisPassword);
            }
            $cache = Cache::redis('tests', sprintf('redis://%s:%d', $redisHost, $redisPort), $client);
            $finishForkedTest($cache->atomic()?->compareAndSet('cas-contended', 0, $worker, 30) === true);
        }
        if ($pid < 0) {
            throw new RuntimeException('Unable to fork a cache contention process.');
        }
        $children[] = $pid;
    }

    $wins = 0;
    foreach ($children as $pid) {
        $wins += \Infocyph\CacheLayer\Tests\Support\CacheFixture::waitForChild($pid) === 0 ? 1 : 0;
    }

    expect($wins)->toBe(1)
        ->and($redisFixtureCache->get('cas-contended'))->toBeGreaterThanOrEqual(1)
        ->and($redisFixtureCache->get('cas-contended'))->toBeLessThanOrEqual(8);
});

test('Redis atomic consumption has one winner under process contention', function () use ($redisHost, $redisPort, $redisPassword, $finishForkedTest, &$redisFixtureCache): void {
    $atomic = $redisFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $redisFixtureCache->set('consume-once', 'payload', 30);

    if (!function_exists('pcntl_fork')) {
        $wins = 0;
        for ($attempt = 0; $attempt < 16; ++$attempt) {
            $wins += $atomic->getAndDelete('consume-once', '__missing__') === 'payload' ? 1 : 0;
        }

        expect($wins)->toBe(1);

        return;
    }

    $children = [];
    for ($worker = 0; $worker < 8; ++$worker) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $client = new Redis;
            $client->connect($redisHost, $redisPort);
            if ($redisPassword !== '') {
                $client->auth($redisPassword);
            }
            $cache = Cache::redis('tests', sprintf('redis://%s:%d', $redisHost, $redisPort), $client);
            $finishForkedTest($cache->atomic()?->getAndDelete('consume-once', '__missing__') === 'payload');
        }
        if ($pid < 0) {
            throw new RuntimeException('Unable to fork a cache contention process.');
        }
        $children[] = $pid;
    }

    $wins = 0;
    foreach ($children as $pid) {
        $wins += \Infocyph\CacheLayer\Tests\Support\CacheFixture::waitForChild($pid) === 0 ? 1 : 0;
    }

    expect($wins)->toBe(1);
});


test('Redis cache clear does not reset isolated atomic counters and large integers stay exact', function () use (&$redisFixtureCache, &$redisFixtureRedisClient): void {
    $counters = AtomicCounters::redis('tests', client: $redisFixtureRedisClient);
    $large = 9_007_199_254_740_993;

    expect($counters->increment('large', $large)->value)->toBe($large)
        ->and($redisFixtureCache->set('ordinary', 'value'))->toBeTrue()
        ->and($redisFixtureCache->clear())->toBeTrue()
        ->and($counters->get('large'))->toBe($large);
});

test('Redis atomic counters preserve TTL, decrement, overflow, and invalid-value contracts', function () use (&$redisFixtureRedisClient): void {
    $counters = AtomicCounters::redis('tests', client: $redisFixtureRedisClient);
    $first = $counters->increment('window', 5, 30);
    $physical = 'cachelayer:counter:tests:window';
    $ttlBefore = $redisFixtureRedisClient->ttl($physical);
    $later = $counters->decrement('window', 2, 30);
    $ttlAfter = $redisFixtureRedisClient->ttl($physical);
    if (!is_int($ttlBefore) || !is_int($ttlAfter)) {
        throw new RuntimeException('Redis did not return the counter TTL.');
    }

    expect($first->initialized)->toBeTrue()
        ->and($later->initialized)->toBeFalse()
        ->and($later->value)->toBe(3)
        ->and($ttlBefore)->toBeGreaterThan(0)
        ->and($ttlAfter)->toBeGreaterThan(0)
        ->and($ttlAfter)->toBeLessThanOrEqual($ttlBefore);

    $redisFixtureRedisClient->set('cachelayer:counter:tests:max', (string) PHP_INT_MAX);
    expect($counters->get('max'))->toBe(PHP_INT_MAX)
        ->and(fn () => $counters->increment('max'))->toThrow(AtomicCounterException::class)
        ->and($counters->get('max'))->toBe(PHP_INT_MAX)
        ->and(fn () => $counters->increment('invalid-ttl', ttlSeconds: PHP_INT_MAX))->toThrow(AtomicCounterException::class)
        ->and($counters->get('invalid-ttl'))->toBeNull();

    $redisFixtureRedisClient->set('cachelayer:counter:tests:out-of-range', '9223372036854775808');
    $redisFixtureRedisClient->set('cachelayer:counter:tests:malformed', '12x');
    $redisFixtureRedisClient->lPush('cachelayer:counter:tests:wrong-type', 'unexpected');
    expect(fn () => $counters->get('out-of-range'))->toThrow(AtomicCounterException::class)
        ->and(fn () => $counters->get('malformed'))->toThrow(AtomicCounterException::class)
        ->and(fn () => $counters->get('wrong-type'))->toThrow(AtomicCounterException::class)
        ->and($counters->get('missing'))->toBeNull();
});

test('Redis counters leave caller-owned queued work and counter state intact', function (int $mode) use (&$redisFixtureRedisClient): void {
    $client = $redisFixtureRedisClient;
    $counters = AtomicCounters::redis('tests', client: $client);
    expect($counters->increment('retained', 7)->value)->toBe(7);

    $client->multi($mode);
    try {
        $client->set('caller-work', 'ready');
        expect(fn() => $counters->increment('refused'))->toThrow(AtomicCounterException::class)
            ->and(fn() => $counters->delete('retained'))->toThrow(AtomicCounterException::class)
            ->and(fn() => $counters->get('retained'))->toThrow(AtomicCounterException::class)
            ->and(fn() => $counters->resetIfEquals('retained', 7))->toThrow(AtomicCounterException::class)
            ->and($client->exec())->toBe([true])
            ->and($client->get('caller-work'))->toBe('ready')
            ->and($counters->get('refused'))->toBeNull()
            ->and($counters->get('retained'))->toBe(7);
    } finally {
        if ($client->getMode() !== Redis::ATOMIC) {
            $client->discard();
        }
        $client->del('caller-work');
    }
})->with(['transaction' => [Redis::MULTI], 'pipeline' => [Redis::PIPELINE]]);

test('Redis atomic counter initialization has exactly one winner under contention', function () use ($redisHost, $redisPort, $redisPassword, &$redisFixtureRedisClient): void {
    $counters = AtomicCounters::redis('tests', client: $redisFixtureRedisClient);
    $wins = AtomicCounterProcessProbe::initializedWinners(
        'redis',
        $redisHost,
        $redisPort,
        $redisPassword,
        'tests',
        'contended-counter',
    );

    expect($wins)->toBe(1)
        ->and($counters->get('contended-counter'))->toBe(8);
});

test('Redis sliding counter renewal leaves the value and expiration intact on rejection', function () use (&$redisFixtureRedisClient): void {
    $counters = AtomicCounters::redis('tests', client: $redisFixtureRedisClient);
    $physical = 'cachelayer:counter:tests:sliding';

    expect($counters->changeSliding('sliding', PHP_INT_MAX, 30)->initialized)->toBeTrue()
        ->and(fn() => $counters->changeSliding('sliding', 1, 300))->toThrow(AtomicCounterException::class)
        ->and($counters->get('sliding'))->toBe(PHP_INT_MAX)
        ->and($redisFixtureRedisClient->ttl($physical))->toBeLessThanOrEqual(30)
        ->and($counters->changeSliding('sliding', PHP_INT_MIN, 300)->value)->toBe(-1)
        ->and($redisFixtureRedisClient->ttl($physical))->toBeGreaterThan(30)
        ->and(fn() => $counters->changeSliding('sliding', 1, PHP_INT_MAX))->toThrow(AtomicCounterException::class)
        ->and($counters->get('sliding'))->toBe(-1)
        ->and($redisFixtureRedisClient->ttl($physical))->toBeLessThanOrEqual(300);
});

test('a Redis Stream read failure preserves cursor progress and local cache data', function () use (&$redisFixtureRedisClient): void {
    $cluster = 'stream-read-failure';
    $transport = new \Infocyph\CacheLayer\Cluster\Transport\RedisStreamInvalidationTransport($redisFixtureRedisClient);
    $event = \Infocyph\CacheLayer\Cluster\Event\InvalidationEvent::key($cluster, 'application', 'item', 'writer');
    $cursor = new \Infocyph\CacheLayer\Cluster\Cursor\SqliteCursorStore(
        ':memory:',
        $cluster,
        'reader',
        'application',
        'test-history',
        new \PDO('sqlite::memory:'),
    );
    $cache = Cache::memory($cluster);
    $recovery = new \Infocyph\CacheLayer\Cluster\Recovery\ClusterRecoveryManager($cache, $cursor, $transport, $cluster);
    expect($transport->consumeAfter($cluster, null, 1)->events)->toBe([])
        ->and($transport->oldestAvailableId($cluster))->toBeNull()
        ->and($transport->newestAvailableId($cluster))->toBeNull();

    $id = $transport->publish($event);
    $cursor->advance($id);
    expect($cache->set('item', 'value'))->toBeTrue()
        ->and($redisFixtureRedisClient->set('cachelayer:invalidation:' . $cluster, 'invalid stream type'))->toBeTrue();

    expect(fn() => $transport->consumeAfter($cluster, $id, 1))
        ->toThrow(\Infocyph\CacheLayer\Cluster\Exception\ClusterTransportException::class)
        ->and(fn() => $transport->newestAvailableId($cluster))
        ->toThrow(\Infocyph\CacheLayer\Cluster\Exception\ClusterTransportException::class)
        ->and(fn() => $recovery->recoverIfRequired())
        ->toThrow(\Infocyph\CacheLayer\Cluster\Exception\ClusterTransportException::class)
        ->and($cursor->current())->toBe($id)
        ->and($cache->get('item'))->toBe('value');
});

test('Redis can split expiring bulk writes into bounded pipelines', function () use (&$redisFixtureRedisClient): void {
    $cache = Cache::redis('chunked-pipeline', client: $redisFixtureRedisClient, options: new CacheOptions(redisPipelineChunkSize: 2));
    $values = ['a' => 0, 'b' => false, 'c' => null, 'd' => 'fourth', 'e' => ['last']];

    expect($cache->setMultiple($values, 300))->toBeTrue()
        ->and($cache->getMultiple(array_keys($values)))->toBe($values)
        ->and(fn() => new CacheOptions(redisPipelineChunkSize: 0))
        ->toThrow(CacheInvalidArgumentException::class);
});

test('Redis stale cleanup never deletes or overwrites a concurrent replacement', function () use (&$redisFixtureRedisClient): void {
    $key = 'cachelayer:guard:race';

    $redisFixtureRedisClient->set($key, 'fresh');
    expect(RedisValueGuard::deleteIfUnchanged($redisFixtureRedisClient, $key, 'stale'))->toBeFalse()
        ->and($redisFixtureRedisClient->get($key))->toBe('fresh')
        ->and(RedisValueGuard::replaceIfUnchanged($redisFixtureRedisClient, $key, 'stale', 'repair'))->toBe('fresh')
        ->and($redisFixtureRedisClient->get($key))->toBe('fresh');

    $redisFixtureRedisClient->set($key, 'stale');
    expect(RedisValueGuard::replaceIfUnchanged($redisFixtureRedisClient, $key, 'stale', 'repair'))->toBe('repair')
        ->and($redisFixtureRedisClient->get($key))->toBe('repair')
        ->and(RedisValueGuard::deleteIfUnchanged($redisFixtureRedisClient, $key, 'repair'))->toBeTrue()
        ->and($redisFixtureRedisClient->get($key))->toBeFalse();
});


test('Redis atomic counters expire fixed windows', function () use (&$redisFixtureRedisClient): void {
    $counters = AtomicCounters::redis('tests', client: $redisFixtureRedisClient);

    expect($counters->increment('short-window', 1, 1)->initialized)->toBeTrue()
        ->and($counters->get('short-window'))->toBe(1);
    usleep(2_000_000);

    expect($counters->get('short-window'))->toBeNull();
});


test('Redis atomic consume discards deferred overlays without resurrection', function () use (&$redisFixtureCache): void {
    $atomic = $redisFixtureCache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    expect($redisFixtureCache->set('deferred-consume', 'stored'))->toBeTrue()
        ->and($redisFixtureCache->saveDeferred($redisFixtureCache->getItem('deferred-consume')->set('pending')))->toBeTrue()
        ->and($atomic->getAndDelete('deferred-consume', 'missing'))->toBe('stored')
        ->and($atomic->getAndDelete('deferred-consume', 'missing'))->toBe('missing')
        ->and($redisFixtureCache->commit())->toBeTrue()
        ->and($redisFixtureCache->get('deferred-consume'))->toBeNull();
});


test('Redis clear in boundary namespace preserves counters locks and invalidation streams', function () use (&$redisFixtureRedisClient): void {
    $cache = Cache::redis('cachelayer', client: $redisFixtureRedisClient);
    $counters = AtomicCounters::redis('audit-counter', client: $redisFixtureRedisClient);
    $locks = new \Infocyph\CacheLayer\Cache\Lock\RedisLockProvider($redisFixtureRedisClient);
    $transport = new \Infocyph\CacheLayer\Cluster\Transport\RedisStreamInvalidationTransport($redisFixtureRedisClient);

    expect($cache->set('ordinary', 'value'))->toBeTrue()
        ->and($counters->increment('window', 5, 30)->value)->toBe(5);

    $held = $locks->acquire('boundary-lock', 0.0, 30.0)
        ?? throw new RuntimeException('Unable to acquire test lock.');
    expect($held->leaseSeconds)->toBe(30.0);

    $eventId = $transport->publish(
        \Infocyph\CacheLayer\Cluster\Event\InvalidationEvent::key(
            'clear-boundary',
            'application',
            'product.42',
            'writer',
        ),
    );
    expect($eventId)->not->toBe('');

    expect($cache->clear())->toBeTrue()
        ->and($cache->get('ordinary'))->toBeNull()
        ->and($counters->get('window'))->toBe(5)
        ->and($locks->acquire('boundary-lock', 0.0, 30.0))->toBeNull()
        ->and($redisFixtureRedisClient->xLen('cachelayer:invalidation:clear-boundary'))->toBe(1);

    expect($locks->refresh($held, 30.0))->toBeTrue()
        ->and($redisFixtureRedisClient->pExpire($held->key, 0))->toBeTrue();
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

test('Redis compare-safe cleanup preserves a concurrent replacement', function () use (&$redisFixtureRedisClient): void {
    $key = 'cachelayer:guard:stale-read';
    $redisFixtureRedisClient->set($key, 'observed-invalid');
    $observed = $redisFixtureRedisClient->get($key);
    if (!is_string($observed)) {
        throw new RuntimeException('Redis did not return the seeded string value.');
    }
    expect($observed)->toBe('observed-invalid');

    $redisFixtureRedisClient->set($key, 'replacement');

    expect(RedisValueGuard::deleteIfUnchanged($redisFixtureRedisClient, $key, $observed))->toBeFalse()
        ->and($redisFixtureRedisClient->get($key))->toBe('replacement');
});

test('tag-stale Redis reads return misses without physically deleting an observed record', function () use (&$redisFixtureCache, &$redisFixtureRedisClient): void {
    expect($redisFixtureCache->setTagged('tagged-stale', 'old', ['products'], 30))->toBeTrue();
    $physical = 'tests:d:tagged-stale';
    expect($redisFixtureRedisClient->exists($physical))->toBe(1);

    expect($redisFixtureCache->invalidateTag('products'))->toBeTrue()
        ->and($redisFixtureCache->get('tagged-stale'))->toBeNull()
        ->and($redisFixtureRedisClient->exists($physical))->toBe(1)
        ->and($redisFixtureCache->setTagged('tagged-stale', 'fresh', ['products'], 30))->toBeTrue()
        ->and($redisFixtureCache->get('tagged-stale'))->toBe('fresh');
});


test('Redis Stream recovery clears stale local state after complete history loss', function () use (&$redisFixtureRedisClient): void {
    $directory = sys_get_temp_dir() . '/cachelayer-redis-history-' . uniqid('', true);
    mkdir($directory, 0700, true);

    try {
        $transport = new \Infocyph\CacheLayer\Cluster\Transport\RedisStreamInvalidationTransport(
            $redisFixtureRedisClient,
            'cachelayer:history:',
        );
        $runtime = \Infocyph\CacheLayer\Cluster\ClusterCache::create(
            new \Infocyph\CacheLayer\Node\NodeCacheConfig(
                $directory . '/node.sqlite',
                'application',
                apcuEnabled: false,
            ),
            new \Infocyph\CacheLayer\Cluster\ClusterCacheConfig(
                'redis-history-loss',
                'consumer',
                'redis-history-loss',
            ),
            $transport,
        );

        $transport->publish(
            \Infocyph\CacheLayer\Cluster\Event\InvalidationEvent::key(
                'redis-history-loss',
                'application',
                'first',
                'writer',
            ),
        );
        expect($runtime->consume())->toBe(1);

        $runtime->cache()->set('stale', 'value', 300);
        $transport->publish(
            \Infocyph\CacheLayer\Cluster\Event\InvalidationEvent::key(
                'redis-history-loss',
                'application',
                'stale',
                'writer',
            ),
        );
        $redisFixtureRedisClient->del('cachelayer:history:redis-history-loss');

        expect($runtime->recoverIfRequired())->toBeTrue()
            ->and($runtime->cache()->get('stale'))->toBeNull()
            ->and($runtime->status()->cursor)->toBeNull()
            ->and($runtime->recoverIfRequired())->toBeFalse();
    } finally {
        if (is_dir($directory)) {
            $files = glob($directory . '/*');
            if ($files === false) {
                throw new RuntimeException('Unable to enumerate cache test files.');
            }
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
    }
});


test('Redis authentication failures do not expose supplied passwords in exception traces', function () use ($redisHost, $redisPort) {
    $secret = 'AUDIT_SENTINEL_40';
    $previousIgnoreArgs = ini_get('zend.exception_ignore_args');
    $previousMaxLen = ini_get('zend.exception_string_param_max_len');
    ini_set('zend.exception_ignore_args', '0');
    ini_set('zend.exception_string_param_max_len', '128');

    try {
        try {
            \Infocyph\CacheLayer\Support\RedisConnection::connect(
                sprintf('redis://:%s@%s:%d', rawurlencode($secret), $redisHost, $redisPort),
            );
        } catch (Throwable $failure) {
            expect((string) $failure)->not->toContain($secret);

            return;
        }
        \PHPUnit\Framework\Assert::fail('Expected Redis authentication with the synthetic secret to fail.');
    } finally {
        if (is_string($previousIgnoreArgs)) {
            ini_set('zend.exception_ignore_args', $previousIgnoreArgs);
        }
        if (is_string($previousMaxLen)) {
            ini_set('zend.exception_string_param_max_len', $previousMaxLen);
        }
    }
});

test('Redis counter deletion preserves missing-key success', function () use (&$redisFixtureRedisClient): void {
    $counters = AtomicCounters::redis('delete-contract', client: $redisFixtureRedisClient);
    $counters->increment('counter');
    expect($counters->delete('counter'))->toBeTrue()
        ->and($counters->get('counter'))->toBeNull()
        ->and($counters->delete('counter'))->toBeTrue();
});

test('cached Redis scripts load on confirmed absence and avoid replaying a successful nil result', function () use (&$redisFixtureRedisClient): void {
    $key = 'script-cache:' . bin2hex(random_bytes(8));
    $script = "-- {$key}\nreturn redis.call('INCR', KEYS[1])";

    expect(RedisValueGuard::evaluateScript($redisFixtureRedisClient, $script, [$key], 1, true))->toBe(1)
        ->and($redisFixtureRedisClient->script('FLUSH'))->toBeTrue()
        ->and(RedisValueGuard::evaluateScript($redisFixtureRedisClient, $script, [$key], 1, true))->toBe(2)
        ->and($redisFixtureRedisClient->getLastError())->toBeNull()
        ->and(RedisValueGuard::evaluateScript($redisFixtureRedisClient, $script, [$key], 1, true))->toBe(3);

    $nil = "redis.call('INCR', KEYS[1]); return false";
    $redisFixtureRedisClient->script('LOAD', $nil);
    $redisFixtureRedisClient->evalSha(str_repeat('0', 40), [], 0);

    expect(RedisValueGuard::evaluateScript($redisFixtureRedisClient, $nil, [$key], 1, true))->toBeFalse()
        ->and($redisFixtureRedisClient->get($key))->toBe('4');

    $failure = "redis.call('INCR', KEYS[1]); return redis.error_reply('ERR fixture failure')";
    $redisFixtureRedisClient->script('LOAD', $failure);
    expect(RedisValueGuard::evaluateScript($redisFixtureRedisClient, $failure, [$key], 1, true))->toBeFalse()
        ->and($redisFixtureRedisClient->get($key))->toBe('5');
});

test('standalone Redis can use native script caching for signed atomic operations', function () use (&$redisFixtureRedisClient): void {
    $cache = Cache::redis('cached-scripts', client: $redisFixtureRedisClient, options: new CacheOptions(
        integrityKey: random_bytes(32),
        failOpen: false,
        redisScriptCache: true,
    ));
    $atomic = $cache->atomic() ?? throw new RuntimeException('Expected Redis atomic capability.');

    expect($atomic->setIfAbsent('entry', 'old'))->toBeTrue()
        ->and($atomic->compareAndSet('entry', 'old', null, 30))->toBeTrue()
        ->and($cache->getMultiple(['absent', 'entry'], 'missing'))->toBe(['absent' => 'missing', 'entry' => null])
        ->and($atomic->getAndDelete('entry', 'missing'))->toBeNull()
        ->and($atomic->getAndDelete('entry', 'missing'))->toBe('missing');
});

test('strict signed Redis state distinguishes rejected records from absence without consuming them', function () use (&$redisFixtureRedisClient): void {
    $plain = Cache::redis('secure-state', client: $redisFixtureRedisClient);
    $strict = Cache::redis('secure-state', client: $redisFixtureRedisClient, options: new CacheOptions(
        integrityKey: random_bytes(32),
        failOpen: false,
    ));
    $atomic = $strict->atomic() ?? throw new RuntimeException('Expected Redis atomic capability.');

    expect($plain->set('unsigned', 'legacy'))->toBeTrue()
        ->and($strict->get('absent', 'missing'))->toBe('missing')
        ->and($strict->getMultiple(['absent'], 'missing'))->toBe(['absent' => 'missing'])
        ->and(fn(): mixed => $strict->get('unsigned'))->toThrow(CacheBackendException::class)
        ->and(fn(): iterable => $strict->getMultiple(['absent', 'unsigned']))->toThrow(CacheBackendException::class)
        ->and(fn(): mixed => $atomic->getAndDelete('unsigned'))->toThrow(CacheBackendException::class)
        ->and(fn(): bool => $atomic->setIfAbsent('unsigned', 'replacement'))->toThrow(CacheBackendException::class)
        ->and(fn(): bool => $atomic->compareAndSet('unsigned', 'legacy', 'replacement'))->toThrow(CacheBackendException::class)
        ->and($plain->get('unsigned'))->toBe('legacy');

    $redisFixtureRedisClient->lPush('secure-state:d:other-type', 'fixture');
    expect(fn(): mixed => $strict->get('other-type'))->toThrow(CacheBackendException::class)
        ->and(fn(): iterable => $strict->getMultiple(['absent', 'other-type']))->toThrow(CacheBackendException::class)
        ->and($strict->set('signed-null', null))->toBeTrue()
        ->and($atomic->getAndDelete('signed-null', 'missing'))->toBeNull()
        ->and($atomic->getAndDelete('absent', 'missing'))->toBe('missing');
});

test('strict signed Redis consumption respects replacements and tag changes during decoding', function () use (&$redisFixtureRedisClient): void {
    $cache = Cache::redis('secure-race', client: $redisFixtureRedisClient, options: new CacheOptions(
        integrityKey: random_bytes(32),
        allowObjects: true,
        failOpen: false,
    ));
    $atomic = $cache->atomic() ?? throw new RuntimeException('Expected Redis atomic capability.');
    $value = [new PausingArrayCacheValue(pauseOnRead: true)];
    expect($cache->set('replacement', $value))->toBeTrue()
        ->and($cache->setTagged('tagged', $value, ['group']))->toBeTrue();

    $consume = new Fiber(fn(): mixed => $atomic->getAndDelete('replacement', 'missing'));
    $consume->start();
    expect($consume->isSuspended())->toBeTrue()
        ->and($cache->set('replacement', 'latest'))->toBeTrue()
        ->and(fn(): mixed => $consume->resume())->toThrow(CacheBackendException::class)
        ->and($cache->get('replacement'))->toBe('latest');

    $tagged = new Fiber(fn(): mixed => $atomic->getAndDelete('tagged', 'missing'));
    $tagged->start();
    expect($tagged->isSuspended())->toBeTrue()
        ->and($cache->invalidateTag('group'))->toBeTrue();
    $tagged->resume();
    expect($tagged->getReturn())->toBe('missing');
});
