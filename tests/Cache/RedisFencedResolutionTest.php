<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache;

use Fiber;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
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
