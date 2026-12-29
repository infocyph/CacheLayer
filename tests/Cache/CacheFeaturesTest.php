<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache;

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Cache\Adapter\FileCacheAdapter;
use Infocyph\CacheLayer\Cache\FreshnessPolicy;
use Infocyph\CacheLayer\Cache\Lock\LockHandle;
use Infocyph\CacheLayer\Cache\Lock\LockProviderInterface;
use Infocyph\CacheLayer\Cache\Metrics\InMemoryCacheMetricsCollector;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

$featuresFixtureCacheDir = '';
$featuresFixtureCache = Cache::nullStore();

beforeEach(function () use (&$featuresFixtureCacheDir, &$featuresFixtureCache): void {
    $featuresFixtureCacheDir = sys_get_temp_dir() . '/pest_cache_features_' . uniqid();
    $featuresFixtureCache = Cache::file('features', $featuresFixtureCacheDir);
});

afterEach(function () use (&$featuresFixtureCacheDir): void {
    if (!is_dir($featuresFixtureCacheDir)) {
        return;
    }

    $it = new RecursiveDirectoryIterator($featuresFixtureCacheDir, FilesystemIterator::SKIP_DOTS);
    $rim = new RecursiveIteratorIterator($it, RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($rim as $file) {
        if (!$file instanceof SplFileInfo) {
            throw new RuntimeException('Unexpected filesystem iterator entry.');
        }
        $path = $file->getRealPath();
        if ($path === false || !file_exists($path)) {
            continue;
        }
        $file->isDir() ? rmdir($path) : unlink($path);
    }
    if (is_dir($featuresFixtureCacheDir)) {
        rmdir($featuresFixtureCacheDir);
    }
});

test('setTagged + invalidateTag removes all tagged keys', function () use (&$featuresFixtureCache): void {
    $featuresFixtureCache->setTagged('k1', 'A', ['grp']);
    $featuresFixtureCache->setTagged('k2', 'B', ['grp']);
    $featuresFixtureCache->set('k3', 'C');

    expect($featuresFixtureCache->invalidateTag('grp'))->toBeTrue()
        ->and($featuresFixtureCache->get('k1'))->toBeNull()
        ->and($featuresFixtureCache->get('k2'))->toBeNull()
        ->and($featuresFixtureCache->get('k3'))->toBe('C');
});

test('remember caches once and supports tag invalidation', function () use (&$featuresFixtureCache): void {
    $count = 0;

    $v1 = $featuresFixtureCache->remember(
        'hot',
        function () use (&$count) {
            $count++;

            return 'payload';
        },
        30,
        ['hot-path'],
    );

    $v2 = $featuresFixtureCache->remember(
        'hot',
        function () use (&$count) {
            $count++;

            return 'should-not-run';
        },
    );

    expect($v1)->toBe('payload')
        ->and($v2)->toBe('payload')
        ->and($count)->toBe(1)
        ->and($featuresFixtureCache->invalidateTag('hot-path'))->toBeTrue()
        ->and($featuresFixtureCache->get('hot'))->toBeNull();
});

test('remember multiple resolves distinct misses and preserves cached nulls and numeric keys', function (): void {
    $cache = Cache::memory('remember-batch');
    expect($cache->set('cached', 'stored'))->toBeTrue()
        ->and($cache->set('null', null))->toBeTrue();
    $resolved = [];
    $items = $cache->rememberMultiple(['cached', '0', 'null', '0', 'missing'], function (string $key) use (&$resolved): ?string {
        $resolved[] = $key;

        return $key === 'missing' ? null : 'resolved';
    }, tags: ['group']);
    $pairs = [];
    foreach ($items as $key => $value) {
        $pairs[] = [$key, $value];
    }

    expect($resolved)->toBe(['0', 'missing'])
        ->and($pairs)->toBe([['cached', 'stored'], ['0', 'resolved'], ['null', null], ['0', 'resolved'], ['missing', null]])
        ->and($cache->hasItem('missing'))->toBeTrue()
        ->and($cache->invalidateTag('group'))->toBeTrue()
        ->and($cache->hasItem('missing'))->toBeFalse()
        ->and($cache->hasItem('null'))->toBeTrue();
});

test('remember multiple validates its entire bounded batch before calling a resolver', function (): void {
    $cache = Cache::memory('remember-batch-invalid');
    $runs = 0;
    $resolver = static function (string $key) use (&$runs): string {
        ++$runs;

        return $key;
    };

    expect(fn(): iterable => $cache->rememberMultiple(['valid', 'invalid key'], $resolver))
        ->toThrow(CacheInvalidArgumentException::class)
        ->and(fn(): iterable => $cache->rememberMultiple(array_fill(0, 1_001, 'valid'), $resolver))
        ->toThrow(CacheInvalidArgumentException::class)
        ->and($runs)->toBe(0);
});

test('remember multiple preserves completed results when a resolver throws', function (): void {
    $cache = Cache::memory('remember-batch-error');
    $resolved = [];
    $resolver = static function (string $key) use (&$resolved): string {
        $resolved[] = $key;
        if ($key === 'second') {
            throw new RuntimeException('resolver failed');
        }

        return $key;
    };

    expect(fn(): iterable => $cache->rememberMultiple(['first', 'second', 'third'], $resolver))
        ->toThrow(RuntimeException::class, 'resolver failed')
        ->and($resolved)->toBe(['first', 'second'])
        ->and($cache->getMultiple(['first', 'second', 'third']))
        ->toBe(['first' => 'first', 'second' => null, 'third' => null]);
});

test('freshness separates hard expiry from the refresh deadline on persisted cache items', function () use (&$featuresFixtureCache): void {
    $policy = new FreshnessPolicy(freshTtl: 30, hardTtl: 60);
    $fail = static fn (): never => throw new RuntimeException('Resolver should not run for a fresh entry.');

    expect($featuresFixtureCache->rememberFresh('freshness', static fn (): string => 'first', $policy))->toBe('first')
        ->and($featuresFixtureCache->rememberFresh('freshness', $fail, $policy))->toBe('first')
        ->and($featuresFixtureCache->get('freshness'))->toBe('first');

    $featuresFixtureCache->save($featuresFixtureCache->getItem('freshness')->expiresAfter(20));
    expect($featuresFixtureCache->rememberFresh('freshness', static fn (): string => 'refreshed', $policy))->toBe('refreshed')
        ->and($featuresFixtureCache->rememberFresh('freshness', $fail, $policy))->toBe('refreshed');

    $featuresFixtureCache->save($featuresFixtureCache->getItem('freshness')->expiresAfter(-1));
    expect(fn (): mixed => $featuresFixtureCache->rememberFresh('freshness', $fail, $policy, allowStaleOn: static fn (): bool => true))
        ->toThrow(RuntimeException::class, 'Resolver should not run for a fresh entry.');
});

test('stale-while-revalidate uses host scheduling and skips obsolete queued work', function (): void {
    $cache = Cache::memory('fresh-scheduled');
    $policy = new FreshnessPolicy(freshTtl: 20, hardTtl: 40);
    $work = [];
    $schedule = static function (string $key, \Closure $refresh) use (&$work): bool {
        expect($key)->toBeIn(['first', 'second']);
        $work[] = $refresh;

        return true;
    };
    $calls = 0;
    $resolve = static function () use (&$calls): int {
        return ++$calls;
    };
    $cache->set('first', 'stale', 10);

    expect($cache->rememberFresh('first', $resolve, $policy, scheduleRefresh: $schedule))->toBe('stale')
        ->and($cache->rememberFresh('first', $resolve, $policy, scheduleRefresh: $schedule))->toBe('stale')
        ->and($work)->toHaveCount(2)
        ->and($calls)->toBe(0);
    $work[0]();
    $work[1]();
    expect($cache->get('first'))->toBe(1)->and($calls)->toBe(1);

    $cache->set('second', 'to-delete', 10);
    $cache->rememberFresh('second', $resolve, $policy, scheduleRefresh: $schedule);
    $cache->delete('second');
    $work[2]();

    expect($cache->has('second'))->toBeFalse()->and($calls)->toBe(1);

    $cache->set('declined', 'stale', 10);
    expect($cache->rememberFresh('declined', $resolve, $policy, scheduleRefresh: static fn (): bool => false))->toBe(2);
});

test('stale-if-error needs an accepted resolver error and a still-live cache entry', function (): void {
    $cache = Cache::memory('fresh-error');
    $policy = new FreshnessPolicy(freshTtl: 20, hardTtl: 40);
    $accept = static fn (\Throwable $error): bool => $error instanceof RuntimeException;
    $cache->set('stale', 'previous', 10);
    $fail = static fn (): never => throw new RuntimeException('Source temporarily unavailable.');

    expect($cache->rememberFresh('stale', $fail, $policy, allowStaleOn: $accept))->toBe('previous')
        ->and(fn (): mixed => $cache->rememberFresh('stale', $fail, $policy))->toThrow(RuntimeException::class)
        ->and(fn (): mixed => $cache->rememberFresh(
            'stale',
            static fn (): never => throw new \Infocyph\Runwire\Exception\CancelledException(
                \Infocyph\Runwire\Runtime\Enum\CancellationReason::DEADLINE_EXCEEDED,
            ),
            $policy,
            allowStaleOn: $accept,
        ))->toThrow(\Infocyph\Runwire\Exception\CancelledException::class)
        ->and(fn (): mixed => $cache->rememberFresh('stale', static function () use ($cache): never {
            $cache->delete('stale');
            throw new RuntimeException('The value was invalidated.');
        }, $policy, allowStaleOn: $accept))->toThrow(RuntimeException::class, 'The value was invalidated.');
});

test('a negative TTL caches null separately and can disable negative caching', function (): void {
    $cache = Cache::memory('fresh-negative');
    $policy = new FreshnessPolicy(freshTtl: 60, hardTtl: 180, negativeTtl: 30);
    $neverResolve = static fn (): never => throw new RuntimeException('Cached null must be a hit.');
    $start = time();

    expect($cache->rememberFresh('negative', static fn (): null => null, $policy))->toBeNull()
        ->and($cache->has('negative'))->toBeTrue()
        ->and($cache->rememberFresh('negative', $neverResolve, $policy))->toBeNull()
        ->and($cache->rememberFresh('false', static fn (): bool => false, $policy))->toBeFalse();

    $negative = $cache->getItem('negative');
    $false = $cache->getItem('false');
    expect($negative instanceof \Infocyph\CacheLayer\Cache\Item\CacheItem ? $negative->expirationTimestamp() : null)
        ->toBeGreaterThanOrEqual($start + 30)->toBeLessThanOrEqual(time() + 30)
        ->and($false instanceof \Infocyph\CacheLayer\Cache\Item\CacheItem ? $false->expirationTimestamp() : null)
        ->toBeGreaterThanOrEqual($start + 180)->toBeLessThanOrEqual(time() + 180);
    expect($cache->rememberFresh('no-negative', static fn (): null => null, new FreshnessPolicy(60, 180, negativeTtl: 0)))
        ->toBeNull()->and($cache->has('no-negative'))->toBeFalse();
});

test('early refresh is bounded and adaptive policies learn successful resolver cost', function (): void {
    $cache = Cache::memory('fresh-early');
    $policy = new FreshnessPolicy(freshTtl: 100_000_000, hardTtl: 100_000_020, earlyRefreshSeconds: 100_000_000);
    $cache->set('early', 'still fresh', 30);
    expect($cache->rememberFresh('early', static fn (): string => 'early refresh', $policy))->toBe('early refresh')
        ->and($policy->earlyRefreshProbability(100_000_000))->toBe(0.0);

    $adaptive = new FreshnessPolicy(30, 60, earlyRefreshSeconds: 10, adaptive: true);
    $initial = $adaptive->earlyRefreshProbability(5);
    expect($cache->rememberFresh('adaptive', static fn (): bool => true, $adaptive))->toBeTrue()
        ->and($adaptive->earlyRefreshProbability(5))->toBeLessThan($initial);
    $fast = $adaptive->earlyRefreshProbability(5);
    $adaptive->observeResolution(30.0);
    expect($adaptive->earlyRefreshProbability(5))->toBeGreaterThan($fast);
});

test('freshness validates all timer settings', function (): void {
    expect(fn (): FreshnessPolicy => new FreshnessPolicy(10, 10))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn (): FreshnessPolicy => new FreshnessPolicy(-1, 30))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn (): FreshnessPolicy => new FreshnessPolicy(10, 30, negativeTtl: 31))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn (): FreshnessPolicy => new FreshnessPolicy(10, 30, earlyRefreshSeconds: 11))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn (): FreshnessPolicy => new FreshnessPolicy(10, 30, adaptive: true))->toThrow(CacheInvalidArgumentException::class);
});

test('a configured batch key limit rejects oversized requests before any mutation', function (): void {
    $cache = Cache::memory('batch-budget', options: new CacheOptions(maxBatchKeys: 2));
    $cache->set('first', true);
    $keys = static function (): \Generator {
        yield 'first';
        yield 'second';
        yield 'first';
        throw new RuntimeException('The key iterable continued after the configured limit.');
    };
    $values = static function (): \Generator {
        yield 'second' => 'new';
        yield 'third' => null;
        yield 'fourth' => false;
        throw new RuntimeException('The value iterable continued after the configured limit.');
    };

    expect(fn (): iterable => $cache->getItems(['first', 'second', 'first']))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn (): iterable => $cache->getMultiple($keys()))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn (): bool => $cache->deleteMultiple($keys()))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn (): bool => $cache->setMultiple($values()))->toThrow(CacheInvalidArgumentException::class)
        ->and($cache->has('first'))->toBeTrue()
        ->and($cache->has('second'))->toBeFalse()
        ->and($cache->setMultiple(['0' => false, 'second' => null]))->toBeTrue()
        ->and($cache->get('0'))->toBeFalse()
        ->and($cache->has('second'))->toBeTrue()
        ->and(fn (): CacheOptions => new CacheOptions(maxBatchKeys: 0))->toThrow(CacheInvalidArgumentException::class);
});

test('get returns callable defaults without executing or caching them', function () use (&$featuresFixtureCache): void {
    $count = 0;
    $default = function () use (&$count): int {
        $count++;
        return 99;
    };

    expect($featuresFixtureCache->get('compute', $default))->toBe($default)
        ->and($featuresFixtureCache->has('compute'))->toBeFalse()
        ->and($count)->toBe(0);
});

test('invalidateTags removes value when duplicate tags are passed', function () use (&$featuresFixtureCache): void {
    $featuresFixtureCache->setTagged('dup', 'V', ['t1', 't1', 't2']);
    $featuresFixtureCache->invalidateTags(['t2', 't1', 't1']);

    expect($featuresFixtureCache->get('dup'))->toBeNull();
});

test('rejects empty tags in tag operations', function () use (&$featuresFixtureCache): void {
    expect(fn() => $featuresFixtureCache->invalidateTag('   '))
        ->toThrow(CacheInvalidArgumentException::class);

    expect(fn() => $featuresFixtureCache->setTagged('x', 'y', ['ok', ' ']))
        ->toThrow(CacheInvalidArgumentException::class);
});

test('remember respects ttl argument expiry', function () use (&$featuresFixtureCache): void {
    $featuresFixtureCache->remember('short', fn() => 'value', 1);

    usleep(2_000_000);

    expect($featuresFixtureCache->get('short'))->toBeNull();
});

test('cached null value does not fall back to default', function () use (&$featuresFixtureCache): void {
    $featuresFixtureCache->set('nullable', null);

    expect($featuresFixtureCache->get('nullable', 'fallback'))->toBeNull()
        ->and($featuresFixtureCache->hasItem('nullable'))->toBeTrue();
});

test('delete on missing key is treated as successful', function () use (&$featuresFixtureCache): void {
    expect($featuresFixtureCache->delete('never-there'))->toBeTrue()
        ->and($featuresFixtureCache->deleteItem('never-there'))->toBeTrue()
        ->and($featuresFixtureCache->deleteItems(['never-there', 'also-missing']))->toBeTrue();
});

test('tag generation invalidation marks prior entries stale', function () use (&$featuresFixtureCache): void {
    $featuresFixtureCache->setTagged('article', 'v1', ['content']);
    expect($featuresFixtureCache->get('article'))->toBe('v1');

    $featuresFixtureCache->invalidateTag('content');
    expect($featuresFixtureCache->get('article'))->toBeNull();

    $featuresFixtureCache->setTagged('article', 'v2', ['content']);
    expect($featuresFixtureCache->get('article'))->toBe('v2');
});

test('valid user keys cannot collide with internal tag metadata', function () use (&$featuresFixtureCache): void {
    $featuresFixtureCache->set('tag.group', 'plain');
    $featuresFixtureCache->setTagged('tagged', 'versioned', ['group']);
    $featuresFixtureCache->invalidateTag('group');

    expect($featuresFixtureCache->get('tag.group'))->toBe('plain')
        ->and($featuresFixtureCache->get('tagged'))->toBeNull();
});

test('file tag rotations remain valid during concurrent updates', function () use (&$featuresFixtureCacheDir): void {
    expect(function_exists('pcntl_fork'))->toBeTrue()
        ->and(function_exists('pcntl_exec'))->toBeTrue();

    $adapter = new FileCacheAdapter('features', $featuresFixtureCacheDir);
    $before = $adapter->getTagGenerations(['concurrent'])['concurrent'];
    $children = [];
    for ($worker = 0; $worker < 4; $worker++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $adapter = new FileCacheAdapter('features', $featuresFixtureCacheDir);
            for ($increment = 0; $increment < 25; $increment++) {
                $adapter->rotateTagGenerations(['concurrent']);
            }
            pcntl_exec(PHP_BINARY, ['-r', '']);
            throw new RuntimeException('Unable to terminate concurrency-test worker.');
        }
        if ($pid < 0) {
            throw new RuntimeException('Unable to fork a tag rotation worker.');
        }
        $children[] = $pid;
    }
    foreach ($children as $pid) {
        expect(\Infocyph\CacheLayer\Tests\Support\CacheFixture::waitForChild($pid))->toBe(0);
    }

    $generation = $adapter->getTagGenerations(['concurrent'])['concurrent'];
    expect($generation)->toMatch('/^[a-f0-9]{32}$/')
        ->and($generation)->not->toBe($before);
});

test('remember uses configured lock provider and lease settings', function (float $wait, float $lease): void {
    $calls = ['acquire' => null, 'refresh' => null, 'release' => 0];

    $provider = new class ($calls) implements LockProviderInterface {
        /** @param array{acquire:array{float,float}|null,refresh:float|null,release:int} $calls */
        public function __construct(private array &$calls) {}

        #[\Override]
        public function acquire(string $key, float $waitSeconds, float $leaseSeconds = 30.0): ?LockHandle
        {
            if ($waitSeconds < 0 || $leaseSeconds <= 0) {
                return null;
            }
            $this->calls['acquire'] = [$waitSeconds, $leaseSeconds];

            return new LockHandle($key, 'tkn', leaseSeconds: $leaseSeconds);
        }

        #[\Override]
        public function refresh(?LockHandle $handle, float $leaseSeconds): bool
        {
            $this->calls['refresh'] = $leaseSeconds;

            return $handle instanceof LockHandle && $leaseSeconds > 0;
        }

        #[\Override]
        public function release(?LockHandle $handle): void
        {
            if (!$handle instanceof LockHandle) {
                return;
            }
            $this->calls['release']++;
        }
    };

    $options = $wait === 5.0 ? new CacheOptions() : new CacheOptions(
        rememberLockWaitSeconds: $wait,
        rememberLockLeaseSeconds: $lease,
    );
    $cache = Cache::memory('guarded-test', $options)->setLockProvider($provider);
    expect($cache->remember('guarded', fn() => 123, 10))->toBe(123)
        ->and($calls['acquire'])->toBe([$wait, $lease])
        ->and($calls['refresh'])->toBe($lease)
        ->and($calls['release'])->toBe(1);
})->with([[5.0, 30.0], [0.0, 2.5]]);

test('remember policy rejects invalid durations and preserves TTL when jitter is disabled', function (): void {
    expect(fn() => new CacheOptions(rememberLockWaitSeconds: INF))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn() => new CacheOptions(rememberLockLeaseSeconds: 0.0))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn() => new CacheOptions(rememberTtlJitterPercent: 101))->toThrow(CacheInvalidArgumentException::class);

    $cache = Cache::memory('remember-no-jitter', new CacheOptions(rememberTtlJitterPercent: 0));
    $before = time();
    expect($cache->remember('item', static fn(): string => 'value', 600))->toBe('value');
    $expiry = \Infocyph\CacheLayer\Cache\Adapter\CachePayloadCodec::expirationFromItem($cache->getItem('item'))['expiresAt'];

    expect($expiry)->toBeGreaterThanOrEqual($before + 600)->toBeLessThanOrEqual(time() + 600);
});

test('remember discards a value invalidated while its resolver runs', function () use (&$featuresFixtureCache): void {
    $value = $featuresFixtureCache->remember('raced', function () use ($featuresFixtureCache): string {
        $featuresFixtureCache->invalidateTag('products');

        return 'stale';
    }, 300, ['products']);

    expect($value)->toBe('stale')
        ->and($featuresFixtureCache->get('raced'))->toBeNull();
});

test('remember rechecks after lock timeout before resolving', function (): void {
    $cache = Cache::memory('timeout-recheck');
    $provider = new class($cache) implements LockProviderInterface {
        public function __construct(private Cache $cache) {}

        /**
         * @throws CacheInvalidArgumentException
         * @throws \Infocyph\CacheLayer\Exceptions\CacheBackendException
         */
        #[\Override]
        public function acquire(string $key, float $waitSeconds, float $leaseSeconds = 30.0): ?LockHandle
        {
            expect($key)->not->toBeEmpty()
                ->and($waitSeconds)->toBeGreaterThanOrEqual(0)
                ->and($leaseSeconds)->toBeGreaterThan(0);
            $this->cache->set('filled', 'winner', 300);

            return null;
        }

        #[\Override]
        public function refresh(?LockHandle $handle, float $leaseSeconds): bool
        {
            expect($handle)->toBeInstanceOf(LockHandle::class)
                ->and($leaseSeconds)->toBeGreaterThan(0);

            return false;
        }

        #[\Override]
        public function release(?LockHandle $handle): void {}
    };
    $runs = 0;
    $cache->setLockProvider($provider);

    expect($cache->remember('filled', function () use (&$runs): string {
        ++$runs;

        return 'loser';
    }))->toBe('winner')
        ->and($runs)->toBe(0);
});

test('remember never stores after lock ownership is lost', function (): void {
    $cache = Cache::memory('lost-lock');
    $provider = new class implements LockProviderInterface {
        #[\Override]
        public function acquire(string $key, float $waitSeconds, float $leaseSeconds = 30.0): LockHandle
        {
            expect($waitSeconds)->toBeGreaterThanOrEqual(0);

            return new LockHandle($key, 'owner', leaseSeconds: $leaseSeconds);
        }

        #[\Override]
        public function refresh(?LockHandle $handle, float $leaseSeconds): bool
        {
            expect($handle)->toBeInstanceOf(LockHandle::class)
                ->and($leaseSeconds)->toBeGreaterThan(0);

            return false;
        }

        #[\Override]
        public function release(?LockHandle $handle): void {}
    };
    $cache->setLockProvider($provider);

    expect($cache->remember('lost', fn(): string => 'computed', 300))->toBe('computed')
        ->and($cache->get('lost'))->toBeNull()
        ->and($cache->exportMetrics()['array']['remember_discarded_after_lock_loss'] ?? 0)->toBe(1);
});

test('remember lock identities include the cache namespace', function (): void {
    $provider = new class implements LockProviderInterface {
        /** @var list<string> */
        private array $keys = [];

        /** @return list<string> */
        public function keys(): array
        {
            return $this->keys;
        }

        #[\Override]
        public function acquire(string $key, float $waitSeconds, float $leaseSeconds = 30.0): LockHandle
        {
            expect($waitSeconds)->toBeGreaterThanOrEqual(0);
            $this->keys[] = $key;

            return new LockHandle($key, bin2hex(random_bytes(16)), leaseSeconds: $leaseSeconds);
        }

        #[\Override]
        public function refresh(?LockHandle $handle, float $leaseSeconds): bool
        {
            expect($handle)->toBeInstanceOf(LockHandle::class)
                ->and($leaseSeconds)->toBeGreaterThan(0);

            return true;
        }

        #[\Override]
        public function release(?LockHandle $handle): void {}
    };
    Cache::memory('tenant-a')->setLockProvider($provider)->remember('same', fn(): int => 1);
    Cache::memory('tenant-b')->setLockProvider($provider)->remember('same', fn(): int => 2);

    $keys = $provider->keys();
    expect($keys)->toHaveCount(2)
        ->and($keys[0])->not->toBe($keys[1]);
});

test('cache items preserve numeric and mutable absolute expiration deadlines', function (): void {
    $cache = Cache::memory('item-expiry-types');
    $deadline = new \DateTime()->setTimestamp(time() + 30);
    $item = \Infocyph\CacheLayer\Tests\Support\CacheFixture::item($cache, 'calendar');
    $item->set('value')->expiresAt($deadline);
    $deadline->modify('+30 seconds');

    expect($cache->save($item))->toBeTrue()
        ->and(\Infocyph\CacheLayer\Tests\Support\CacheFixture::item($cache, 'calendar')->expirationTimestamp())
        ->toBe($deadline->getTimestamp());

    $started = time();
    expect($cache->set('integer', 'value', 60))->toBeTrue();
    $expiresAt = \Infocyph\CacheLayer\Tests\Support\CacheFixture::item($cache, 'integer')->expirationTimestamp();
    expect($expiresAt)->toBeGreaterThanOrEqual($started + 60)
        ->and($expiresAt)->toBeLessThanOrEqual(time() + 60);
});

test('metrics collector exports hit and miss counters', function () use (&$featuresFixtureCache): void {
    $collector = new InMemoryCacheMetricsCollector();
    $featuresFixtureCache->setMetricsCollector($collector);

    $featuresFixtureCache->get('x');
    $featuresFixtureCache->set('x', 1);
    $featuresFixtureCache->get('x');

    $metrics = $featuresFixtureCache->exportMetrics();
    $adapter = 'file';

    expect($metrics[$adapter]['get_miss'] ?? 0)->toBeGreaterThanOrEqual(1)
        ->and($metrics[$adapter]['get_hit'] ?? 0)->toBeGreaterThanOrEqual(1)
        ->and($metrics[$adapter]['set'] ?? 0)->toBeGreaterThanOrEqual(1);
});

test('facade and atomic metrics can be disabled and re-enabled', function (): void {
    $cache = Cache::memory('metrics-switch');
    $atomic = $cache->atomic() ?? throw new RuntimeException('Expected an atomic memory cache.');
    expect($cache->get('missing'))->toBeNull()
        ->and($cache->exportMetrics()['array']['get'] ?? 0)->toBe(1);

    $cache->setMetricsCollector(null);
    expect($cache->set('ordinary', 1))->toBeTrue()
        ->and($atomic->setIfAbsent('claim', 2))->toBeTrue()
        ->and($cache->exportMetrics())->toBe([]);

    $cache->setMetricsCollector(new InMemoryCacheMetricsCollector());
    expect($atomic->getAndDelete('claim'))->toBe(2)
        ->and($cache->exportMetrics()['array']['atomic_get_and_delete_hit'] ?? 0)->toBe(1)
        ->and($cache->exportMetrics()['array']['get'] ?? 0)->toBe(0);
});

test('detailed metrics time backend and resolver operations without changing their results', function (): void {
    $cache = Cache::memory('metrics-detail', new CacheOptions(detailedMetrics: true));
    $atomic = $cache->atomic() ?? throw new RuntimeException('Expected an atomic memory cache.');

    expect($cache->get('missing'))->toBeNull()
        ->and($cache->set('entry', 1))->toBeTrue()
        ->and($atomic->getAndDelete('entry'))->toBe(1)
        ->and($cache->remember('resolved', static function (): int {
            usleep(1_000);

            return 2;
        }))->toBe(2)
        ->and($cache->remember('resolved', static fn(): int => 3))->toBe(2)
        ->and(fn(): mixed => $cache->remember('failure', static fn(): never => throw new RuntimeException('resolver failed')))
        ->toThrow(RuntimeException::class, 'resolver failed');

    $metrics = $cache->exportMetrics()['array'] ?? [];
    expect($metrics['read_timed'] ?? 0)->toBeGreaterThanOrEqual(5)
        ->and($metrics['write_timed'] ?? 0)->toBe(2)
        ->and($metrics['atomic_get_and_delete_timed'] ?? 0)->toBe(1)
        ->and($metrics['lock_acquire_timed'] ?? 0)->toBe(2)
        ->and($metrics['resolver_timed'] ?? 0)->toBe(2)
        ->and($metrics['resolver_microseconds'] ?? 0)->toBeGreaterThanOrEqual(1_000)
        ->and($metrics['resolver_exceptions'] ?? 0)->toBe(1)
        ->and($metrics['backend_failure'] ?? 0)->toBe(0);

    $cache->setMetricsCollector(null);
    expect($cache->get('resolved'))->toBe(2)
        ->and($cache->exportMetrics())->toBe([]);
});

test('metrics export hook receives snapshot', function () use (&$featuresFixtureCache): void {
    $snapshot = null;

    $featuresFixtureCache
        ->setMetricsExportHook(function (array $metrics) use (&$snapshot): void {
            $snapshot = $metrics;
        });

    $featuresFixtureCache->get('hook-miss');
    $exported = $featuresFixtureCache->exportMetrics();

    expect($snapshot)->toBeArray()
        ->and($snapshot)->toBe($exported);
});

test('payload compression can be enabled without changing values', function () use (&$featuresFixtureCacheDir): void {
    $payload = str_repeat('cache-layer-payload-', 128);
    $cache = Cache::file(
        'compressed-features',
        $featuresFixtureCacheDir,
        new CacheOptions(compressionThreshold: 128, compressionLevel: 6),
    );
    $cache->set('big', $payload);

    expect($cache->get('big'))->toBe($payload);
});
