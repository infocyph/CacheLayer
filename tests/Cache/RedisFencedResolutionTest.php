<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache;

use Fiber;
use Infocyph\CacheLayer\Cache\Adapter\ArrayCacheAdapter;
use Infocyph\CacheLayer\Cache\Adapter\RedisCacheAdapter;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Cache\Lock\RedisLockProvider;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Infocyph\CacheLayer\Tests\Support\CacheFixture;
use Redis;
use RuntimeException;

/** @throws RuntimeException */
function fencedRedisClient(string $backend): Redis
{
    $prefix = strtoupper($backend);
    $host = CacheFixture::environment('IC_' . $prefix . '_HOST')
        ?? CacheFixture::environment('CACHELAYER_' . $prefix . '_HOST') ?? '127.0.0.1';
    $port = (int) (CacheFixture::environment('IC_' . $prefix . '_PORT')
        ?? CacheFixture::environment('CACHELAYER_' . $prefix . '_PORT') ?? 6379);
    $password = getenv('IC_' . $prefix . '_PASSWORD');
    if ($password === false) {
        $password = CacheFixture::environment('CACHELAYER_' . $prefix . '_PASSWORD')
            ?? CacheFixture::environment('IC_SERVICE_PASSWORD') ?? '';
    }

    $client = new Redis();
    if (!$client->connect($host, $port, 1.0) || ($password !== '' && !$client->auth($password))) {
        throw new RuntimeException('The fenced resolver fixture requires a native Redis-compatible service.');
    }

    return $client;
}

test('shared tier recovery rejects values promoted before a peer restored the authority', function (string $backend): void {
    $namespace = 'tier-recovery-' . bin2hex(random_bytes(8));
    $upper = new ArrayCacheAdapter(maxEntries: 16);
    $peerUpper = new ArrayCacheAdapter(maxEntries: 16);
    $authority = new RedisCacheAdapter($namespace, client: fencedRedisClient($backend));
    $peerAuthority = new RedisCacheAdapter($namespace, client: fencedRedisClient($backend));
    $reader = Cache::tiered(
        [$upper, $authority],
        writeToL1: false,
        promoteKey: static function (string $key): bool {
            if ($key === 'delayed' && Fiber::getCurrent() !== null) {
                Fiber::suspend();
            }

            return true;
        },
        sharedRecovery: true,
    );
    $peer = Cache::tiered([$peerUpper, $peerAuthority], writeToL1: false, sharedRecovery: true);

    try {
        expect($peer->setMultiple(['cached' => 'old', 'delayed' => 'old', 'bulk' => 'old']))->toBeTrue()
            ->and($reader->get('cached'))->toBe('old')
            ->and($upper->hasItem('cached'))->toBeFalse()
            ->and($peer->reconcileUpperTiers())->toBeTrue()
            ->and($reader->get('cached'))->toBe('old')
            ->and($reader->getMultiple(['bulk']))->toBe(['bulk' => 'old'])
            ->and($upper->hasItem('cached'))->toBeTrue()
            ->and($upper->hasItem('bulk'))->toBeTrue();

        expect($peer->setTagged('tagged', 42, ['source']))->toBeTrue()
            ->and($reader->get('tagged'))->toBe(42);
        $tagged = $reader->getItem('tagged');
        expect($tagged instanceof CacheItem ? array_keys($tagged->getTagGenerations()) : null)->toBe(['source'])
            ->and($peer->invalidateTag('source'))->toBeTrue()
            ->and($reader->get('tagged'))->toBeNull();

        $read = new Fiber(fn(): mixed => $reader->get('delayed'));
        $read->start();
        expect($read->isSuspended())->toBeTrue();

        $peer->bypassUpperTierReads();
        expect($peer->setMultiple(['cached' => 'new', 'delayed' => 'new', 'bulk' => 'new']))->toBeTrue()
            ->and($reader->get('cached'))->toBe('new')
            ->and($reader->getMultiple(['bulk']))->toBe(['bulk' => 'new'])
            ->and($peer->reconcileUpperTiers())->toBeTrue();

        $read->resume();
        expect($read->getReturn())->toBe('old')
            ->and($upper->getItem('delayed')->get())->toBe('old')
            ->and($reader->get('delayed'))->toBe('new')
            ->and($reader->getMultiple(['cached', 'bulk']))->toBe(['cached' => 'new', 'bulk' => 'new']);

        $item = $reader->getItem('delayed');
        expect($item instanceof CacheItem ? $item->getTagGenerations() : null)->toBe([]);
        $peer->bypassUpperTierReads();
        expect($reader->reconcileUpperTiers())->toBeTrue()
            ->and($peer->get('cached'))->toBe('new')
            ->and($peerUpper->hasItem('cached'))->toBeTrue()
            ->and($peer->clear())->toBeTrue()
            ->and($peer->set('cached', 'after-clear'))->toBeTrue()
            ->and($reader->get('cached'))->toBe('after-clear')
            ->and($upper->getItem('cached')->get())->toBe('new');
    } finally {
        $peer->clear();
    }
})->with(['redis', 'valkey']);

test('shared tier recovery requires a bounded read-through upper tier and supported authority', function (): void {
    $redis = new RedisCacheAdapter(client: fencedRedisClient('redis'));
    $bounded = new ArrayCacheAdapter(maxEntries: 16);
    expect(fn(): Cache => Cache::tiered([new ArrayCacheAdapter(), $redis], writeToL1: false, sharedRecovery: true))
        ->toThrow(CacheInvalidArgumentException::class)
        ->and(fn(): Cache => Cache::tiered([$bounded, $redis], sharedRecovery: true))
        ->toThrow(CacheInvalidArgumentException::class)
        ->and(fn(): Cache => Cache::tiered([$bounded, new ArrayCacheAdapter()], writeToL1: false, sharedRecovery: true))
        ->toThrow(CacheInvalidArgumentException::class);
});

test('native cache atomics never enter caller-owned Redis queues', function (string $backend, int $mode): void {
    $factory = $backend === 'redis' ? Cache::redis(...) : Cache::valkey(...);
    $client = fencedRedisClient($backend);
    $namespace = 'atomic-queue-' . bin2hex(random_bytes(8));
    $cache = $factory($namespace, client: $client, options: new CacheOptions(failOpen: false));
    $atomic = $cache->atomic() ?? throw new RuntimeException('Expected atomic capability.');
    $locks = new RedisLockProvider($client, $namespace . ':l:');
    $handle = $locks->acquire('held', waitSeconds: 0.0) ?? throw new RuntimeException('Expected a native lock.');
    expect($cache->set('existing', 'keep'))->toBeTrue();
    try {
        $client->multi($mode);
        $client->set($namespace . ':d:caller', 'queued');
        $locks->release($handle);
        expect(fn(): mixed => $atomic->getAndDelete('existing'))->toThrow(CacheBackendException::class)
            ->and(fn(): bool => $atomic->setIfAbsent('missing', 'wrong'))->toThrow(CacheBackendException::class)
            ->and(fn(): bool => $atomic->compareAndSet('existing', 'keep', 'wrong'))->toThrow(CacheBackendException::class)
            ->and(fn(): bool => $locks->refresh($handle, 60.0))->toThrow(RuntimeException::class)
            ->and(fn(): mixed => $locks->acquire('other', 0.0))->toThrow(RuntimeException::class)
            ->and($client->exec())->toBe([true])
            ->and($locks->refresh($handle, 1.0))->toBeTrue()
            ->and($cache->get('existing'))->toBe('keep')
            ->and($cache->get('missing'))->toBeNull();
    } finally {
        $locks->release($handle);
        $cache->clear();
    }
})->with(['redis', 'valkey'])->with([Redis::MULTI, Redis::PIPELINE]);

test('native resolver reservations are invisible and revoked by peer mutations', function (string $backend, string $mutation): void {
    $factory = $backend === 'redis' ? Cache::redis(...) : Cache::valkey(...);
    $namespace = 'fenced-' . bin2hex(random_bytes(8));
    $options = new CacheOptions(failOpen: false, integrityKey: random_bytes(32), redisScriptCache: true);
    $reader = $factory($namespace, client: fencedRedisClient($backend), options: $options);
    $writer = $factory($namespace, client: fencedRedisClient($backend), options: $options);
    $atomic = $writer->atomic() ?? throw new RuntimeException('Expected atomic capability.');
    $exchange = $writer->atomicExchange() ?? throw new RuntimeException('Expected atomic exchange.');

    try {
        $pending = new Fiber(fn(): mixed => $reader->rememberFenced('value', static function (): string {
            Fiber::suspend();

            return 'old';
        }, ttl: 60, tags: ['report']));
        $pending->start();
        expect($pending->isSuspended())->toBeTrue()
            ->and($writer->get('value', 'miss'))->toBe('miss')
            ->and($writer->getMultiple(['value'], 'miss'))->toBe(['value' => 'miss'])
            ->and($atomic->compareAndSet('value', null, 'unexpected'))->toBeFalse()
            ->and($exchange->compareAndDelete('value', null))->toBeFalse()
            ->and(fn(): mixed => $writer->rememberFenced('value', static fn(): string => 'unexpected'))
            ->toThrow(CacheBackendException::class);

        $expected = match ($mutation) {
            'overwrite' => $writer->set('value', 'new'),
            'bulk-write' => $writer->setMultiple(['value' => 'new']),
            'delete' => $writer->delete('value'),
            'bulk-delete' => $writer->deleteMultiple(['value']),
            'clear' => $writer->clear(),
            'tag' => $writer->invalidateTag('report'),
            'claim' => $atomic->setIfAbsent('value', 'new'),
            'consume' => $atomic->getAndDelete('value', 'miss') === 'miss',
            'exchange' => $exchange->getAndSet('value', 'new', default: 'miss') === 'miss',
            default => throw new RuntimeException('Unknown fenced resolver mutation.'),
        };
        expect($expected)->toBeTrue();
        $pending->resume();
        $saved = in_array($mutation, ['overwrite', 'bulk-write', 'claim', 'exchange'], true) ? 'new' : 'miss';
        expect($pending->getReturn())->toBe('old')
            ->and($reader->get('value', 'miss'))->toBe($saved);
    } finally {
        $writer->clear();
    }
})->with(['redis', 'valkey'])->with(['overwrite', 'bulk-write', 'delete', 'bulk-delete', 'clear', 'tag', 'claim', 'consume', 'exchange']);

test('native lease expiry creates a new owner and stale cleanup preserves its reservation', function (string $backend): void {
    $factory = $backend === 'redis' ? Cache::redis(...) : Cache::valkey(...);
    $namespace = 'fenced-lease-' . bin2hex(random_bytes(8));
    $client = fencedRedisClient($backend);
    $reader = $factory($namespace, client: $client, options: new CacheOptions(rememberLockLeaseSeconds: 0.1));
    $writer = $factory($namespace, client: fencedRedisClient($backend));
    $pause = static function (): void {
        Fiber::suspend();
    };

    try {
        $old = new Fiber(fn(): mixed => $reader->rememberFenced('value', $pause));
        $old->start();
        expect($old->isSuspended())->toBeTrue();
        usleep(150_000);

        $new = new Fiber(fn(): mixed => $writer->rememberFenced('value', static function () use ($pause): string {
            $pause();

            return 'live';
        }));
        $new->start();
        expect($new->isSuspended())->toBeTrue();
        $old->resume();
        expect(fn(): mixed => $reader->rememberFenced('value', static fn(): string => 'unexpected'))->toThrow(CacheBackendException::class);

        $new->resume();
        expect($new->getReturn())->toBe('live')
            ->and($reader->get('value'))->toBe('live');
    } finally {
        $writer->clear();
    }
})->with(['redis', 'valkey']);

test('strict native reads report wrong-type failures without an integrity key', function (string $backend): void {
    $factory = $backend === 'redis' ? Cache::redis(...) : Cache::valkey(...);
    $namespace = 'strict-type-' . bin2hex(random_bytes(8));
    $client = fencedRedisClient($backend);
    $strict = $factory($namespace, client: $client, options: new CacheOptions(failOpen: false));
    $open = $factory($namespace, client: $client);
    $physical = $namespace . ':d:item';

    try {
        expect($client->lPush($physical, 'fixture'))->toBe(1)
            ->and($strict->get('absent', 'missing'))->toBe('missing')
            ->and($strict->getMultiple(['absent'], 'missing'))->toBe(['absent' => 'missing'])
            ->and(fn(): mixed => $strict->get('item'))->toThrow(CacheBackendException::class)
            ->and(fn(): iterable => $strict->getMultiple(['item', 'absent']))->toThrow(CacheBackendException::class)
            ->and($open->getMultiple(['item', 'absent'], 'missing'))->toBe(['item' => 'missing', 'absent' => 'missing'])
            ->and($client->lIndex($physical, 0))->toBe('fixture');
    } finally {
        $client->del($physical);
    }
})->with(['redis', 'valkey']);

test('strict native bulk reads honor injected Redis serializer and prefix options', function (): void {
    $client = fencedRedisClient('redis');
    $client->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
    $client->setOption(Redis::OPT_PREFIX, 'strict-option-test:');
    $strict = Cache::redis('fixture', client: $client, options: new CacheOptions(failOpen: false));

    try {
        expect($strict->set('item', 'value', 60))->toBeTrue()
            ->and($strict->getMultiple(['item', 'absent'], 'missing'))->toBe(['item' => 'value', 'absent' => 'missing']);
    } finally {
        $strict->delete('item');
    }
});

test('native fenced resolvers can replace stale tagged records and reject invalid signed records', function (string $backend): void {
    $factory = $backend === 'redis' ? Cache::redis(...) : Cache::valkey(...);
    $namespace = 'fenced-signed-' . bin2hex(random_bytes(8));
    $client = fencedRedisClient($backend);
    $cache = $factory($namespace, client: $client, options: new CacheOptions(failOpen: false, integrityKey: random_bytes(32)));
    $key = $namespace . ':d:item';

    try {
        expect($cache->setTagged('item', 'stale', ['report']))->toBeTrue()
            ->and($cache->invalidateTag('report'))->toBeTrue()
            ->and($cache->rememberFenced('item', static fn(): string => 'live', tags: ['report']))->toBe('live')
            ->and($cache->get('item'))->toBe('live')
            ->and($cache->invalidateTag('report'))->toBeTrue()
            ->and($cache->has('item'))->toBeFalse()
            ->and($client->set($key, 'invalid'))->toBeTrue()
            ->and(fn(): mixed => $cache->rememberFenced('item', static fn(): string => 'unexpected'))
            ->toThrow(CacheBackendException::class)
            ->and($client->get($key))->toBe('invalid');

        $client->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
        expect(fn(): mixed => $cache->rememberFenced('item', static fn(): string => 'unexpected'))
            ->toThrow(CacheInvalidArgumentException::class);
        $client->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
        $client->multi();
        try {
            expect(fn(): mixed => $cache->rememberFenced('reserved', static fn(): string => 'unexpected'))
                ->toThrow(CacheInvalidArgumentException::class);
        } finally {
            $client->discard();
        }
        expect($cache->has('reserved'))->toBeFalse();
    } finally {
        $client->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
        $cache->clear();
    }
})->with(['redis', 'valkey']);
