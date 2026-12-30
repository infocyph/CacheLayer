<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache;

use Fiber;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Cache\Adapter\AbstractCacheAdapter;
use Infocyph\CacheLayer\Cache\Adapter\ArrayCacheAdapter;
use Infocyph\CacheLayer\Cache\Adapter\BoundedArrayStore;
use Infocyph\CacheLayer\Cache\Adapter\CachePayloadCodec;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Tests\Cache\Support\PausingArrayCacheValue;
use Psr\Cache\CacheItemInterface;
use ReflectionProperty;
use RuntimeException;

$arrayFixtureCache = Cache::nullStore();

beforeEach(function () use (&$arrayFixtureCache): void {
    $arrayFixtureCache = Cache::memory('array-tests');
});

test('array adapter supports basic set/get/delete', function () use (&$arrayFixtureCache): void {
    expect($arrayFixtureCache->set('alpha', 1))->toBeTrue()
        ->and($arrayFixtureCache->get('alpha'))->toBe(1)
        ->and($arrayFixtureCache->delete('alpha'))->toBeTrue()
        ->and($arrayFixtureCache->get('alpha'))->toBeNull();
});

test('array adapter getItem returns the shared CacheItem', function () use (&$arrayFixtureCache): void {
    $item = $arrayFixtureCache->getItem('x');

    expect($item)->toBeInstanceOf(CacheItem::class)
        ->and($item->isHit())->toBeFalse();
});

test('array adapter honors ttl', function () use (&$arrayFixtureCache): void {
    $arrayFixtureCache->set('ttl', 'v', 1);
    usleep(2_000_000);

    expect($arrayFixtureCache->get('ttl'))->toBeNull();
});

test('array adapter supports getItems', function () use (&$arrayFixtureCache): void {
    $arrayFixtureCache->set('a', 'A');
    $arrayFixtureCache->set('b', 'B');

    $items = iterator_to_array($arrayFixtureCache->getItems(['a', 'b', 'c']));

    expect($items['a']->isHit())->toBeTrue()
        ->and($items['a']->get())->toBe('A')
        ->and($items['b']->get())->toBe('B')
        ->and($items['c']->isHit())->toBeFalse();
});

test('array atomic writes preserve changes during replacement encoding', function (string $operation): void {
    $cache = Cache::memory('array-atomic-write', new CacheOptions(allowObjects: true, failOpen: false));
    $atomic = $cache->atomic() ?? throw new RuntimeException('Expected an atomic array cache.');
    if ($operation !== 'insert') {
        expect($cache->setTagged('value', 'original', ['group']))->toBeTrue();
    }
    $writer = new Fiber(fn(): bool => $operation === 'insert'
        ? $atomic->setIfAbsent('value', new PausingArrayCacheValue())
        : $atomic->compareAndSet('value', 'original', new PausingArrayCacheValue()));
    $writer->start();
    expect($writer->isSuspended())->toBeTrue();

    if ($operation === 'invalidate') {
        expect($cache->invalidateTag('group'))->toBeTrue();
    } else {
        expect($cache->set('value', 'replacement'))->toBeTrue();
    }
    $writer->resume();

    expect($writer->getReturn())->toBeFalse()
        ->and($cache->get('value'))->toBe($operation === 'invalidate' ? null : 'replacement');
})->with(['insert', 'replace', 'invalidate']);

test('array atomic consume preserves a replacement during record hydration', function (): void {
    $cache = Cache::memory('array-atomic-read', new CacheOptions(allowObjects: true, failOpen: false));
    $atomic = $cache->atomic() ?? throw new RuntimeException('Expected an atomic array cache.');
    expect($cache->set('value', new PausingArrayCacheValue(pauseOnRead: true)))->toBeTrue();

    $reader = new Fiber(fn(): mixed => $atomic->getAndDelete('value', 'miss'));
    $reader->start();
    expect($reader->isSuspended())->toBeTrue()
        ->and($cache->set('value', 'replacement'))->toBeTrue();
    $reader->resume();

    expect($reader->getReturn())->toBe('miss')
        ->and($cache->get('value'))->toBe('replacement');
});

test('array atomic consume returns persisted state when a new deferred value is queued', function (): void {
    $adapter = new ArrayCacheAdapter('array-atomic-deferred');
    $cache = new Cache($adapter, options: new CacheOptions(allowObjects: true, failOpen: false));
    $atomic = $cache->atomic() ?? throw new RuntimeException('Expected an atomic array cache.');
    expect($cache->set('value', new PausingArrayCacheValue(pauseOnRead: true)))->toBeTrue();

    $reader = new Fiber(fn(): mixed => $atomic->getAndDelete('value'));
    $reader->start();
    expect($reader->isSuspended())->toBeTrue()
        ->and($cache->saveDeferred($adapter->createItem('value')->set('pending')))->toBeTrue();
    $reader->resume();

    expect($reader->getReturn())->toBeInstanceOf(PausingArrayCacheValue::class)
        ->and($cache->commit())->toBeTrue()
        ->and($cache->get('value'))->toBe('pending');
});

test('fenced array resolution does not republish after invalidation or replacement', function (string $change): void {
    $adapter = new ArrayCacheAdapter('fenced-resolver');
    $cache = new Cache($adapter);
    $other = new Cache($adapter);
    $resolution = new Fiber(fn(): mixed => $cache->rememberFenced('item', static function (): string {
        Fiber::suspend();

        return 'resolved-before-change';
    }, tags: ['group']));
    $resolution->start();
    expect($resolution->isSuspended())->toBeTrue();
    expect(match ($change) {
        'delete' => $other->delete('item'),
        'delete-batch' => $adapter->deleteItems(['item']),
        'clear' => $adapter->clear(),
        'tag' => $other->invalidateTag('group'),
        'write' => $other->set('item', 'new'),
        'deferred' => $other->saveDeferred($adapter->createItem('item')->set('new')),
        default => false,
    })->toBeTrue();
    $resolution->resume();
    expect($resolution->getReturn())->toBe('resolved-before-change')
        ->and($cache->get('item'))->toBe(in_array($change, ['write', 'deferred'], true) ? 'new' : null);
})->with(['delete', 'delete-batch', 'clear', 'tag', 'write', 'deferred']);

test('fenced array resolution keeps a single live owner', function (): void {
    $cache = Cache::memory('fenced-resolver-owners');
    $runs = 0;
    $first = new Fiber(fn(): mixed => $cache->rememberFenced('item', static function (): string {
        Fiber::suspend();

        return 'former-owner';
    }));
    $first->start();
    expect($first->isSuspended())->toBeTrue()
        ->and(fn(): mixed => $cache->rememberFenced('item', function () use (&$runs): void {
            ++$runs;
        }))->toThrow(CacheBackendException::class);
    expect($cache->delete('item'))->toBeTrue()
        ->and($cache->rememberFenced('item', fn(): string => 'current'))->toBe('current');
    $first->resume();

    expect($first->getReturn())->toBe('former-owner')
        ->and($cache->get('item'))->toBe('current')
        ->and($runs)->toBe(0);
});

test('fenced array resolution discards publication when its lease expires', function (): void {
    $cache = Cache::memory('fenced-resolver-expiry', new CacheOptions(rememberLockLeaseSeconds: 0.001));
    $value = $cache->rememberFenced('item', static function (): string {
        usleep(10_000);

        return 'expired';
    });

    expect($value)->toBe('expired')
        ->and($cache->get('item'))->toBeNull();
});

test('fenced array resolution checks ownership after object encoding resumes', function (): void {
    $cache = Cache::memory('fenced-resolver-encoding', new CacheOptions(allowObjects: true));
    $first = new Fiber(fn(): mixed => $cache->rememberFenced('item', fn() => new PausingArrayCacheValue()));
    $first->start();
    $atomic = $cache->atomic() ?? throw new RuntimeException('Expected an atomic array cache.');
    expect($first->isSuspended())->toBeTrue()
        ->and($atomic->setIfAbsent('item', 'current'))->toBeTrue();
    $first->resume();

    expect($first->getReturn())->toBeInstanceOf(PausingArrayCacheValue::class)
        ->and($cache->get('item'))->toBe('current');
});

test('fenced array resolution releases a failed resolver and denies unqualified stores', function (): void {
    $cache = Cache::memory('fenced-resolver-failure');
    expect(fn(): mixed => $cache->rememberFenced('item', static function (): never {
        throw new RuntimeException('resolver failure');
    }))->toThrow(RuntimeException::class, 'resolver failure')
        ->and($cache->rememberFenced('item', fn(): int => 3))->toBe(3)
        ->and($cache->get('item'))->toBe(3)
        ->and(fn(): mixed => Cache::nullStore()->rememberFenced('item', fn(): int => 1))
        ->toThrow(CacheInvalidArgumentException::class)
        ->and(fn(): mixed => Cache::memory(maxEntries: 1)->rememberFenced('item', fn(): int => 1))
        ->toThrow(CacheInvalidArgumentException::class);
});

test('fenced array resolution limits active reservations and reuses released capacity', function (): void {
    $cache = Cache::memory('fenced-resolver-capacity');
    $active = [];
    try {
        foreach (range(1, 128) as $index) {
            $fiber = new Fiber(fn(): mixed => $cache->rememberFenced('item.' . $index, static function (): int {
                Fiber::suspend();

                return 1;
            }));
            $fiber->start();
            $active[] = $fiber;
        }

        expect(fn(): mixed => $cache->rememberFenced('overflow', fn(): int => 2))->toThrow(CacheBackendException::class);
        $active[0]->resume();
        expect($cache->rememberFenced('overflow', fn(): int => 2))->toBe(2);
    } finally {
        foreach ($active as $fiber) {
            if ($fiber->isSuspended()) {
                $fiber->resume();
            }
        }
    }
});

test('bounded memory uses FIFO by last write for disposable entries', function (): void {
    $cache = Cache::memory('bounded-fifo', maxEntries: 2);

    expect($cache->isAuthoritative())->toBeFalse()
        ->and($cache->atomic())->toBeNull()
        ->and($cache->authenticationStateLock())->toBeNull()
        ->and($cache->setMultiple(['first' => 1, 'second' => 2]))->toBeTrue()
        ->and($cache->get('first'))->toBe(1)
        ->and($cache->set('third', 3))->toBeTrue()
        ->and($cache->get('first'))->toBeNull()
        ->and($cache->set('second', 22))->toBeTrue()
        ->and($cache->set('fourth', 4))->toBeTrue()
        ->and($cache->getMultiple(['second', 'third', 'fourth']))
        ->toBe(['second' => 22, 'third' => null, 'fourth' => 4]);

    $adapter = new ArrayCacheAdapter('bounded-direct', maxEntries: 1);
    expect($adapter->save($adapter->createItem('kept')->set(1)))->toBeTrue()
        ->and($adapter->atomicSetIfAbsent($adapter->createItem('claim')->set(1)))->toBeFalse()
        ->and($adapter->atomicCompareAndSet('kept', 1, $adapter->createItem('kept')->set(2)))->toBeFalse()
        ->and($adapter->atomicGetAndDelete('kept')->isHit())->toBeFalse()
        ->and($adapter->getItem('kept')->get())->toBe(1);
});

test('bounded LRU preserves recently read values across single and bulk lookups', function (bool $native): void {
    $cache = Cache::memory(maxEntries: 3, nativeScalarReads: $native, lru: true);
    expect($cache->setMultiple(['a' => null, 'b' => 2, 'c' => 3]))->toBeTrue()
        ->and($cache->get('a', 'miss'))->toBeNull()
        ->and(iterator_to_array($cache->getMultiple(['b', 'missing'], 'miss')))->toBe(['b' => 2, 'missing' => 'miss'])
        ->and($cache->set('d', 4))->toBeTrue()
        ->and($cache->get('c', 'miss'))->toBe('miss')
        ->and($cache->get('a', 'miss'))->toBeNull()
        ->and($cache->get('b'))->toBe(2)
        ->and(fn(): Cache => Cache::memory(lru: true))->toThrow(CacheInvalidArgumentException::class);
})->with([false, true]);

test('bounded array admits a write by reclaiming an unread expired entry before evicting a live entry', function (): void {
    $adapter = new ArrayCacheAdapter(maxEntries: 2);
    $cache = new Cache($adapter);
    expect($cache->set('first', 'keep'))->toBeTrue()
        ->and($cache->set('expiring', 'short', 1))->toBeTrue();
    usleep(1_100_000);
    expect($cache->set('new', 'written'))->toBeTrue()
        ->and($adapter->capacityMetrics())->toBe(['retained_entries' => 2, 'capacity_evictions' => 0])
        ->and($cache->get('first'))->toBe('keep')
        ->and($cache->get('expiring'))->toBeNull();
});

test('native scalar reads preserve cache admission, expiry, nulls and eviction', function (): void {
    $cache = Cache::memory('native-array', new CacheOptions(maxPayloadBytes: 256), maxEntries: 3, nativeScalarReads: true);
    expect($cache->atomic())->toBeNull()
        ->and($cache->set('null', null))->toBeTrue()
        ->and($cache->get('null', 'miss'))->toBeNull()
        ->and($cache->set('string', 'value'))->toBeTrue()
        ->and($cache->set('string', str_repeat('x', 256)))->toBeFalse()
        ->and($cache->get('string'))->toBe('value')
        ->and($cache->setTagged('tagged', 'old', ['group']))->toBeTrue()
        ->and($cache->invalidateTag('group'))->toBeTrue()
        ->and($cache->get('tagged', 'miss'))->toBe('miss')
        ->and($cache->set('short', false, 1))->toBeTrue()
        ->and($cache->get('short', 'miss'))->toBeFalse()
        ->and($cache->get('null', 'miss'))->toBe('miss');

    usleep(1_100_000);
    expect($cache->get('short', 'miss'))->toBe('miss')
        ->and($cache->get('string'))->toBe('value')
        ->and(fn(): Cache => Cache::memory(nativeScalarReads: true))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn(): Cache => Cache::memory(maxEntries: 3, maxRetainedBytes: 256, nativeScalarReads: true))
        ->toThrow(CacheInvalidArgumentException::class);
});

test('native scalar reads retain the encoded representation for signed or compressed caches', function (): void {
    $signed = new ArrayCacheAdapter('native-signed', maxEntries: 2, nativeScalarReads: true);
    $compressed = new ArrayCacheAdapter('native-compressed', maxEntries: 2, nativeScalarReads: true);
    $signedCache = new Cache($signed, options: new CacheOptions(integrityKey: random_bytes(32), failOpen: false));
    $compressedCache = new Cache($compressed, options: new CacheOptions(compressionThreshold: 1));
    $value = str_repeat('payload', 200);
    $state = new ReflectionProperty(ArrayCacheAdapter::class, 'boundedStore');
    $signedStore = $state->getValue($signed);
    $compressedStore = $state->getValue($compressed);
    if (!$signedStore instanceof BoundedArrayStore || !$compressedStore instanceof BoundedArrayStore) {
        throw new RuntimeException('Expected bounded array stores.');
    }

    expect($signedCache->set('value', $value))->toBeTrue()
        ->and($compressedCache->set('value', $value))->toBeTrue()
        ->and($signedStore->get('native-signed:d:value'))->toStartWith('cl3-sig:')
        ->and($compressedStore->get('native-compressed:d:value'))->toStartWith('cl2-gz:')
        ->and($signedCache->get('value'))->toBe($value)
        ->and($compressedCache->get('value'))->toBe($value);
});

test('eligible native writes avoid encoding when the payload cap is explicitly disabled', function (): void {
    $adapter = new ArrayCacheAdapter('native-admission', maxEntries: 2, nativeScalarReads: true);
    $cache = new Cache($adapter, options: new CacheOptions(maxPayloadBytes: null));
    $codec = new ReflectionProperty(AbstractCacheAdapter::class, 'codec');

    expect($cache->set('scalar', 'native'))->toBeTrue()
        ->and($cache->get('scalar'))->toBe('native')
        ->and($codec->getValue($adapter))->toBeNull()
        ->and($cache->set('structured', ['encoded']))->toBeTrue()
        ->and($cache->get('structured'))->toBe(['encoded'])
        ->and($codec->getValue($adapter))->toBeInstanceOf(CachePayloadCodec::class);
});

test('bounded memory accounts for encoded bytes after writes, deletion and clear', function (): void {
    $value = str_repeat('x', 20);
    $limit = 2 * strlen(new CachePayloadCodec()->encode($value, null));
    $cache = Cache::memory('bounded-bytes', new CacheOptions(detailedMetrics: true), maxRetainedBytes: $limit);

    expect($cache->setMultiple(['a' => $value, 'b' => $value]))->toBeTrue()
        ->and($cache->set('a', str_repeat('x', $limit)))->toBeFalse()
        ->and($cache->get('a'))->toBe($value)
        ->and($cache->delete('a'))->toBeTrue()
        ->and($cache->set('c', $value))->toBeTrue()
        ->and($cache->get('b'))->toBe($value)
        ->and($cache->set('d', $value))->toBeTrue()
        ->and($cache->get('b'))->toBeNull()
        ->and($cache->clear())->toBeTrue()
        ->and($cache->setMultiple(['e' => $value, 'f' => $value]))->toBeTrue()
        ->and($cache->get('e'))->toBe($value)
        ->and($cache->get('f'))->toBe($value);
    $metrics = $cache->exportMetrics()['array'] ?? [];
    expect($metrics['retained_entries'] ?? null)->toBe(2)
        ->and($metrics['retained_encoded_bytes'] ?? null)->toBe($limit)
        ->and($metrics['capacity_evictions'] ?? null)->toBe(1);
});

test('bounded memory retains existing tag generations at capacity', function (): void {
    $cache = Cache::memory('bounded-tags', maxTagGenerations: 1);

    expect($cache->setTagged('old', 'old', ['group']))->toBeTrue()
        ->and($cache->setTagged('overflow', 'overflow', ['other']))->toBeFalse()
        ->and($cache->invalidateTag('other'))->toBeFalse()
        ->and($cache->get('old'))->toBe('old')
        ->and($cache->invalidateTag('group'))->toBeTrue()
        ->and($cache->get('old'))->toBeNull()
        ->and($cache->clear())->toBeTrue()
        ->and($cache->setTagged('new', 'new', ['other']))->toBeTrue()
        ->and(fn() => Cache::memory(maxEntries: 0))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn() => Cache::memory(maxRetainedBytes: 0))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn() => Cache::memory(maxTagGenerations: 0))->toThrow(CacheInvalidArgumentException::class);
});

test('deferred byte capacity accounts for encoded snapshots across removals and flushes', function (): void {
    $value = str_repeat('a', 20);
    $size = strlen(new CachePayloadCodec()->encode($value, null));
    $cache = Cache::memory('deferred-bytes', new CacheOptions(maxDeferredBytes: 2 * $size));

    expect($cache->saveDeferred($cache->getItem('first')->set($value)))->toBeTrue()
        ->and($cache->saveDeferred($cache->getItem('second')->set($value)))->toBeTrue()
        ->and($cache->saveDeferred($cache->getItem('first')->set(str_repeat('x', $size * 2))))->toBeFalse()
        ->and($cache->get('first'))->toBe($value)
        ->and($cache->saveDeferred($cache->getItem('third')->set($value)))->toBeFalse()
        ->and($cache->delete('first'))->toBeTrue()
        ->and($cache->saveDeferred($cache->getItem('third')->set($value)))->toBeTrue()
        ->and($cache->commit())->toBeTrue()
        ->and($cache->get('third'))->toBe($value)
        ->and($cache->saveDeferred($cache->getItem('fourth')->set($value)))->toBeTrue()
        ->and($cache->clear())->toBeTrue()
        ->and($cache->saveDeferred($cache->getItem('fifth')->set($value)))->toBeTrue();
});

test('bounded deferred values detach objects and check capacity after serialization resumes', function (): void {
    $value = str_repeat('a', 1_000);
    $size = strlen(new CachePayloadCodec()->encode($value, null));
    $cache = Cache::memory('deferred-detached', new CacheOptions(allowObjects: true, maxDeferredBytes: $size));
    $object = (object) ['version' => 'original'];
    expect($cache->saveDeferred($cache->getItem('state')->set($object)))->toBeTrue();
    $object->version = 'mutated';

    expect($cache->get('state'))->toEqual((object) ['version' => 'original'])
        ->and($cache->commit())->toBeTrue()
        ->and($cache->get('state'))->toEqual((object) ['version' => 'original']);

    $write = new Fiber(fn(): bool => $cache->saveDeferred($cache->getItem('pending')->set(new PausingArrayCacheValue())));
    $write->start();
    expect($write->isSuspended())->toBeTrue()
        ->and($cache->saveDeferred($cache->getItem('current')->set($value)))->toBeTrue();
    $write->resume();
    expect($write->getReturn())->toBeFalse()
        ->and($cache->get('pending'))->toBeNull()
        ->and($cache->get('current'))->toBe($value);
});

test('bounded deferred queues reject new keys at capacity and allow replacements', function (): void {
    $cache = Cache::memory('bounded-deferred', new CacheOptions(maxDeferredEntries: 1));

    expect($cache->saveDeferred($cache->getItem('first')->set(1)))->toBeTrue()
        ->and($cache->saveDeferred($cache->getItem('second')->set(2)))->toBeFalse()
        ->and($cache->get('first'))->toBe(1)
        ->and($cache->saveDeferred($cache->getItem('first')->set(3)))->toBeTrue()
        ->and($cache->commit())->toBeTrue()
        ->and($cache->get('first'))->toBe(3)
        ->and($cache->saveDeferred($cache->getItem('second')->set(2)))->toBeTrue()
        ->and(fn() => new CacheOptions(maxDeferredEntries: 0))->toThrow(CacheInvalidArgumentException::class);
});

test('deferred commit uses one bulk persistence call and retains failures', function (?int $budget): void {
    $adapter = new class extends AbstractCacheAdapter
    {
        public int $bulkCalls = 0;

        public ?bool $nestedCommit = null;

        #[\Override]
        public function clear(): bool
        {
            return true;
        }

        #[\Override]
        public function deleteItem(string $key): bool
        {
            return $key !== "\0";
        }

        #[\Override]
        public function deleteItems(array $keys): bool
        {
            foreach ($keys as $key) {
                if ($key === "\0") {
                    return false;
                }
            }

            return true;
        }

        #[\Override]
        public function getItem(string $key): CacheItem
        {
            return new CacheItem($this, $key);
        }

        /**
         * @return array<string, CacheItem>
         * @throws CacheInvalidArgumentException
         */
        #[\Override]
        public function multiFetch(array $keys): array
        {
            return array_fill_keys($keys, new CacheItem($this, 'unused'));
        }

        #[\Override]
        public function hasItem(string $key): bool
        {
            return $key === "\0";
        }

        #[\Override]
        public function save(CacheItemInterface $item): bool
        {
            unset($item);

            return true;
        }

        /**
         * @throws CacheInvalidArgumentException
         * @throws \InvalidArgumentException
         * @throws \RuntimeException
         */
        #[\Override]
        public function saveItems(array $items): bool
        {
            foreach ($items as $item) {
                expect($item->get())->toBeInt();
            }
            $this->bulkCalls++;
            if ($this->bulkCalls === 2) {
                $this->saveDeferred($this->createItem('first')->set(3));
                $this->nestedCommit = $this->commit();
            }

            return $this->bulkCalls > 1;
        }
    };

    $adapter->configureOptions(new CacheOptions(maxDeferredBytes: $budget));
    $adapter->saveDeferred($adapter->getItem('first')->set(1));
    $adapter->saveDeferred($adapter->getItem('second')->set(2));

    expect($adapter->commit())->toBeFalse()
        ->and($adapter->bulkCalls)->toBe(1)
        ->and($adapter->commit())->toBeTrue()
        ->and($adapter->bulkCalls)->toBe(2)
        ->and($adapter->nestedCommit)->toBeFalse()
        ->and($adapter->commit())->toBeTrue()
        ->and($adapter->bulkCalls)->toBe(3)
        ->and($adapter->commit())->toBeTrue()
        ->and($adapter->bulkCalls)->toBe(3);
})->with([null, 1_024]);

test('deferred state obeys PSR ordering and snapshot semantics', function (): void {
    $cache = Cache::memory('deferred-contract');
    $cache->set('overwrite', 'stored');
    $queued = $cache->getItem('overwrite')->set('queued');
    expect($cache->saveDeferred($queued))->toBeTrue()
        ->and($cache->get('overwrite'))->toBe('queued')
        ->and($cache->hasItem('overwrite'))->toBeTrue()
        ->and(iterator_to_array($cache->getItems(['overwrite']))['overwrite']->get())->toBe('queued');

    $queued->set('mutated-after-queue');
    expect($cache->get('overwrite'))->toBe('queued');

    expect($cache->set('overwrite', 'immediate'))->toBeTrue()
        ->and($cache->commit())->toBeTrue()
        ->and($cache->get('overwrite'))->toBe('immediate');

    $delete = $cache->getItem('delete')->set('queued-delete');
    expect($cache->saveDeferred($delete))->toBeTrue()
        ->and($cache->delete('delete'))->toBeTrue()
        ->and($cache->commit())->toBeTrue()
        ->and($cache->get('delete'))->toBeNull();

    $clear = $cache->getItem('clear')->set('queued-clear');
    expect($cache->saveDeferred($clear))->toBeTrue()
        ->and($cache->clear())->toBeTrue()
        ->and($cache->commit())->toBeTrue()
        ->and($cache->get('clear'))->toBeNull();
});

test('deferred null and expired values retain hit and expiry semantics', function (): void {
    $cache = Cache::memory('deferred-values');

    $null = $cache->getItem('null')->set(null);
    expect($cache->saveDeferred($null))->toBeTrue()
        ->and($cache->hasItem('null'))->toBeTrue()
        ->and($cache->get('null', 'fallback'))->toBeNull();

    $expired = $cache->getItem('expired')->set('gone')->expiresAfter(-1);
    expect($cache->saveDeferred($expired))->toBeTrue()
        ->and($cache->hasItem('expired'))->toBeFalse()
        ->and($cache->get('expired'))->toBeNull()
        ->and($cache->commit())->toBeTrue()
        ->and($cache->get('expired'))->toBeNull();
});

test('direct PSR pool rejects invalid keys and missing deletes succeed', function (): void {
    $pool = new ArrayCacheAdapter('direct-contract');
    $pool->save($pool->getItem('valid')->set('value'));

    expect(fn() => $pool->getItem('bad:key'))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn() => $pool->hasItem('bad:key'))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn() => $pool->deleteItem('bad:key'))->toThrow(CacheInvalidArgumentException::class)
        ->and(fn() => $pool->deleteItems(['valid', 'bad:key']))->toThrow(CacheInvalidArgumentException::class)
        ->and($pool->getItem('valid')->get())->toBe('value')
        ->and($pool->deleteItem('missing'))->toBeTrue()
        ->and($pool->deleteItems(['missing-a', 'missing-b']))->toBeTrue();
});
