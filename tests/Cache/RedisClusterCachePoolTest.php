<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache;

use Infocyph\CacheLayer\Tests\Cache\Support\RedisClusterDouble;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;

$redisClusterFixture = new class(new RedisClusterDouble(), Cache::nullStore()) {
    public function __construct(public RedisClusterDouble $cluster, public Cache $cache) {}
};

beforeEach(function () use ($redisClusterFixture): void {
    $redisClusterFixture->cluster = new RedisClusterDouble();

    $redisClusterFixture->cache = Cache::redisCluster(
        'cluster-tests',
        ['127.0.0.1:7000'],
        1.0,
        1.0,
        false,
        $redisClusterFixture->cluster,
    );
});

test('redis cluster adapter bulk-fetches cross-slot values', function () use ($redisClusterFixture): void {
    $redisClusterFixture->cache->setMultiple(['alpha' => 'A', 'beta' => 'B', 'gamma' => 'C']);
    $before = $redisClusterFixture->cluster->mgetCalls;

    expect($redisClusterFixture->cache->getMultiple(['alpha', 'missing', 'beta']))
        ->toBe(['alpha' => 'A', 'missing' => null, 'beta' => 'B'])
        ->and($redisClusterFixture->cluster->mgetCalls)->toBeGreaterThan($before);
});

test('redis cluster preserves physical keys and tag ordering within a bucket', function () use ($redisClusterFixture): void {
    $cache = $redisClusterFixture->cache;
    expect($cache->set('slot.7', 'plain'))->toBeTrue()
        ->and($cache->setMultiple(['slot.12' => 'expiring', 'other' => 'peer'], 60))->toBeTrue()
        ->and($cache->getMultiple(['slot.12', 'other', 'slot.7']))
        ->toBe(['slot.12' => 'expiring', 'other' => 'peer', 'slot.7' => 'plain'])
        ->and($redisClusterFixture->cluster->keys())
        ->toContain('cluster-tests:{cluster-tests-18}:d:slot.7', 'cluster-tests:{cluster-tests-18}:d:slot.12')
        ->and($cache->setTagged('tagged.first', 'first', ['slot.7']))->toBeTrue()
        ->and($cache->setTagged('tagged.second', 'second', ['slot.12']))->toBeTrue()
        ->and($cache->setTagged('tagged.both', 'both', ['slot.12', 'slot.7']))->toBeTrue()
        ->and($cache->invalidateTags(['slot.12']))->toBeTrue()
        ->and($cache->getMultiple(['tagged.first', 'tagged.second', 'tagged.both']))
        ->toBe(['tagged.first' => 'first', 'tagged.second' => null, 'tagged.both' => null])
        ->and($cache->deleteMultiple(['slot.12', 'slot.7']))->toBeTrue()
        ->and($cache->getMultiple(['slot.12', 'other', 'slot.7']))
        ->toBe(['slot.12' => null, 'other' => 'peer', 'slot.7' => null]);
});

test('redis cluster adapter honors ttl', function () use ($redisClusterFixture): void {
    $redisClusterFixture->cache->set('ttl', 'v', 1);
    usleep(2_000_000);

    expect($redisClusterFixture->cache->get('ttl'))->toBeNull();
});

test('redis cluster distinguishes a failed batch reply from absent records', function (): void {
    $cluster = new RedisClusterDouble();
    $open = Cache::redisCluster('cluster-tests', client: $cluster);
    $strict = Cache::redisCluster('cluster-tests', client: $cluster, options: new CacheOptions(failOpen: false));
    $atomic = $strict->atomic() ?? throw new \RuntimeException('Expected atomic capability.');
    expect($strict->set('record', 'cached'))->toBeTrue()
        ->and($cluster->mget(['absent-physical-key']))->toBe([false]);

    $cluster->failBatchRead = true;
    expect($cluster->mget(['absent-physical-key']))->toBeFalse()
        ->and(fn(): mixed => $strict->get('record'))->toThrow(CacheBackendException::class)
        ->and(fn(): iterable => $strict->getMultiple(['record']))->toThrow(CacheBackendException::class)
        ->and(fn(): bool => $strict->setTagged('tagged', 'value', ['group']))->toThrow(CacheBackendException::class)
        ->and(fn(): bool => $atomic->setIfAbsent('record', 'replacement'))->toThrow(CacheBackendException::class)
        ->and($open->get('record', 'fallback'))->toBe('fallback');

    $cluster->failBatchRead = false;
    expect($strict->getMultiple(['missing', 'record']))->toBe(['missing' => null, 'record' => 'cached'])
        ->and($strict->get('tagged'))->toBeNull();
});

test('redis cluster adapter rejects a partial expiring transaction write', function () use ($redisClusterFixture): void {
    $redisClusterFixture->cluster->failTransactionCommand = true;

    expect($redisClusterFixture->cache->setMultiple(['first' => 1, 'second' => 2], 60))->toBeFalse();
});

test('redis cluster groups expiring bulk writes into bounded bucket transactions', function () use ($redisClusterFixture): void {
    $values = [];
    $buckets = [];
    for ($index = 0; $index < 100; $index++) {
        $key = 'bucketed.' . $index;
        $values[$key] = $index;
        $buckets[hexdec(substr(hash('xxh3', $key), 0, 8)) % 128] = true;
    }

    expect($redisClusterFixture->cache->setMultiple($values, 60))->toBeTrue()
        ->and($redisClusterFixture->cluster->setexCalls)->toBe(100)
        ->and($redisClusterFixture->cluster->transactionCalls)->toBe(count($buckets));
});

test('redis cluster clear rotates bucket generations without a permanent key index', function () use ($redisClusterFixture): void {
    $redisClusterFixture->cache->setMultiple(['a' => 1, 'b' => 2]);
    $redisClusterFixture->cache->clear();

    expect($redisClusterFixture->cache->getMultiple(['a', 'b']))->toBe(['a' => null, 'b' => null])
        ->and(implode('|', $redisClusterFixture->cluster->keys()))->not->toContain('__keys');
});

test('missing bucket generation cannot resurrect data written before clear', function () use ($redisClusterFixture): void {
    $redisClusterFixture->cache->set('old', 'stale');
    $redisClusterFixture->cache->clear();
    $redisClusterFixture->cluster->dropGenerationFor('old');

    expect($redisClusterFixture->cache->get('old'))->toBeNull();
});

test('redis cluster exposes atomic capability with one-winner semantics', function () use ($redisClusterFixture): void {
    $atomic = $redisClusterFixture->cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    expect($atomic->setIfAbsent('claim', 'first', 30))->toBeTrue()
        ->and($atomic->setIfAbsent('claim', 'second', 30))->toBeFalse()
        ->and($redisClusterFixture->cache->get('claim'))->toBe('first');
});

test('redis cluster atomic compare-and-set uses strict live-value semantics', function () use ($redisClusterFixture): void {
    $atomic = $redisClusterFixture->cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $redisClusterFixture->cache->set('cas', 1, 30);

    expect($atomic->compareAndSet('cas', '1', 2, 30))->toBeFalse()
        ->and($atomic->compareAndSet('cas', 1, 2, 30))->toBeTrue()
        ->and($atomic->compareAndSet('cas', 1, 3, 30))->toBeFalse()
        ->and($redisClusterFixture->cache->get('cas'))->toBe(2);
});

test('redis cluster atomic compare-and-set rejects tagged and cleared values', function () use ($redisClusterFixture): void {
    $atomic = $redisClusterFixture->cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    $redisClusterFixture->cache->setTagged('tagged', 'v1', ['group'], 30);
    expect($atomic->compareAndSet('tagged', 'v1', 'v2', 30))->toBeFalse();

    $redisClusterFixture->cache->set('cleared', 'v1', 30);
    $redisClusterFixture->cache->clear();

    expect($atomic->compareAndSet('cleared', 'v1', 'v2', 30))->toBeFalse();
});

test('redis cluster atomic compare-and-set replacement honors ttl', function () use ($redisClusterFixture): void {
    $atomic = $redisClusterFixture->cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $redisClusterFixture->cache->set('cas-ttl', 'v1', 30);

    expect($atomic->compareAndSet('cas-ttl', 'v1', 'v2', 1))->toBeTrue();
    usleep(2_000_000);

    expect($redisClusterFixture->cache->get('cas-ttl'))->toBeNull();
});

test('redis cluster atomic consume returns a value once', function () use ($redisClusterFixture): void {
    $atomic = $redisClusterFixture->cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $redisClusterFixture->cache->set('consume', ['ok' => true], 30);

    expect($atomic->getAndDelete('consume', 'missing'))->toBe(['ok' => true])
        ->and($atomic->getAndDelete('consume', 'missing'))->toBe('missing');
});

test('redis cluster atomic set replaces data invalidated by clear', function () use ($redisClusterFixture): void {
    $atomic = $redisClusterFixture->cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $redisClusterFixture->cache->set('claim', 'stale', 30);
    $redisClusterFixture->cache->clear();

    expect($atomic->setIfAbsent('claim', 'fresh', 30))->toBeTrue()
        ->and($redisClusterFixture->cache->get('claim'))->toBe('fresh');
});

test('redis cluster atomic consume rejects data invalidated by clear', function () use ($redisClusterFixture): void {
    $atomic = $redisClusterFixture->cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');
    $redisClusterFixture->cache->set('consume', 'stale', 30);
    $redisClusterFixture->cache->clear();

    expect($atomic->getAndDelete('consume', 'missing'))->toBe('missing')
        ->and($redisClusterFixture->cache->get('consume'))->toBeNull();
});

test('redis cluster atomic ttl expires before the next claim', function () use ($redisClusterFixture): void {
    $atomic = $redisClusterFixture->cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    expect($atomic->setIfAbsent('claim', 'first', 1))->toBeTrue();
    usleep(2_000_000);

    expect($atomic->setIfAbsent('claim', 'second', 30))->toBeTrue()
        ->and($redisClusterFixture->cache->get('claim'))->toBe('second');
});


test('redis cluster leaves stale data for safe overwrite instead of deleting after read', function () use ($redisClusterFixture): void {
    expect($redisClusterFixture->cache->set('stale-race', 'value'))->toBeTrue();

    $physical = null;
    foreach ($redisClusterFixture->cluster->keys() as $key) {
        if (str_ends_with($key, ':d:stale-race')) {
            $physical = $key;
            break;
        }
    }
    $physical ??= throw new \RuntimeException('Expected the physical Redis cluster record.');

    $redisClusterFixture->cluster->set($physical, 'invalid-payload');

    expect($redisClusterFixture->cache->get('stale-race'))->toBeNull()
        ->and($redisClusterFixture->cluster->get($physical))->toBe('invalid-payload');
});

test('redis cluster generation repair fails closed without overwriting unexpected state', function () use ($redisClusterFixture): void {
    expect($redisClusterFixture->cache->set('generation-race', 'value'))->toBeTrue();

    $generation = null;
    foreach ($redisClusterFixture->cluster->keys() as $key) {
        if (str_ends_with($key, ':m:generation')) {
            $generation = $key;
            break;
        }
    }
    $generation ??= throw new \RuntimeException('Expected the Redis cluster generation record.');

    $redisClusterFixture->cluster->set($generation, 'malformed-generation');

    expect($redisClusterFixture->cache->get('generation-race'))->toBeNull()
        ->and($redisClusterFixture->cluster->get($generation))->toBe('malformed-generation');
});


test('redis cluster atomic consume discards deferred overlays without resurrection', function () use ($redisClusterFixture): void {
    $atomic = $redisClusterFixture->cache->atomic() ?? throw new \RuntimeException('The test requires atomic cache capability.');

    expect($redisClusterFixture->cache->set('deferred-consume', 'stored'))->toBeTrue()
        ->and($redisClusterFixture->cache->saveDeferred($redisClusterFixture->cache->getItem('deferred-consume')->set('pending')))->toBeTrue()
        ->and($atomic->getAndDelete('deferred-consume', 'missing'))->toBe('stored')
        ->and($atomic->getAndDelete('deferred-consume', 'missing'))->toBe('missing')
        ->and($redisClusterFixture->cache->commit())->toBeTrue()
        ->and($redisClusterFixture->cache->get('deferred-consume'))->toBeNull();
});

test('Redis cluster double exposes failed native transaction results', function (): void {
    $double = new RedisClusterDouble();
    $double->multi(1);
    $double->setex('first', 10, 'one');
    $double->failTransactionCommand = true;
    $double->setex('second', 10, 'two');

    expect($double->exec())->toBe([true, false])
        ->and($double->transactionCalls)->toBe(1);
});

test('Redis cluster script double executes every atomic operation with strict generation and value checks', function (): void {
    $double = new RedisClusterDouble();
    $double->set('generation', '1');

    expect($double->eval('cachelayer:atomic-set-if-absent', ['generation', 'key', '1', 'first', '30', '0'], 2))->toBe(1)
        ->and($double->eval('cachelayer:atomic-set-if-absent', ['generation', 'key', '1', 'other', '30', '0'], 2))->toBe(0)
        ->and($double->eval('cachelayer:atomic-compare-and-set', ['generation', 'key', '0', 'first', 'second', '30'], 2))->toBe(-1)
        ->and($double->eval('cachelayer:atomic-compare-and-set', ['generation', 'key', '1', 'first', 'second', '30'], 2))->toBe(1)
        ->and($double->eval('cachelayer:atomic-get-and-delete', ['generation', 'key'], 2))->toBe(['1', 'second'])
        ->and($double->get('key'))->toBeFalse();
});
