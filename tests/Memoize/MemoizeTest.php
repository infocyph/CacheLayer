<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Memoize;

use Infocyph\CacheLayer\Memoize\Memoizer;
use Closure;
use Fiber;
use ReflectionClass;
use stdClass;
use WeakReference;
use Infocyph\CacheLayer\Memoize\MemoizeTrait;
use Infocyph\CacheLayer\Memoize\OnceMemoizer;

beforeEach(function () {
    Memoizer::instance()->flush();
    OnceMemoizer::instance()->flush();
});

it('memoize() returns Memoizer when called without args', function () {
    $memoizer = memoize();
    expect($memoizer)->toBeInstanceOf(Memoizer::class);
});

it('memoize() caches global callables', function () {
    $fn = fn (int $x): int => $x + 1;

    $a = memoize($fn, [1]);
    $b = memoize($fn, [1]);

    expect($a)->toBe(2)->and($b)->toBe(2);

    $memoizer = memoize();
    if (!$memoizer instanceof Memoizer) {
        throw new \RuntimeException('Expected a memoizer instance.');
    }
    $stats = $memoizer->stats();
    expect($stats)->toMatchArray([
        'hits' => 1,
        'misses' => 1,
        'total' => 2,
    ]);
});

it('remember() returns Memoizer when called with no object', function () {
    $memoizer = remember();
    expect($memoizer)->toBeInstanceOf(Memoizer::class);
});

it('remember() caches per-instance callables', function () {
    $obj = new stdClass;
    $counter = 0;
    $fn = function () use (&$counter): int {
        return ++$counter;
    };

    $first = remember($obj, $fn);
    $second = remember($obj, $fn);

    expect($first)->toBe(1)
        ->and($second)->toBe(1);
    $memoizer = memoize();
    if (!$memoizer instanceof Memoizer) {
        throw new \RuntimeException('Expected a memoizer instance.');
    }
    expect($memoizer->stats()['hits'])->toBe(1);
});

it('once() keeps distinct source lines independent', function () {
    $counter = 0;

    $value = (function () use (&$counter): mixed {
        return once(function () use (&$counter): int {
            return ++$counter;
        });
    })();

    $valueAgain = (function () use (&$counter): mixed {
        return once(function () use (&$counter): int {
            return ++$counter;
        });
    })();

    expect($value)->toBe(1)
        ->and($valueAgain)->toBe(2)
        ->and($counter)->toBe(2);
});

it('memoizer distinguishes closure captures and object instances', function () {
    $make = static fn(int $offset): Closure => fn(int $value): int => $value + $offset;
    $first = $make(10);
    $second = $make(20);
    $service = static fn(int $offset): object => new class($offset) {
        public function __construct(private int $offset) {}

        public function calculate(int $value): int
        {
            return $value + $this->offset;
        }
    };
    $serviceA = $service(10);
    $serviceB = $service(20);

    expect(memoize($first, [1]))->toBe(11)
        ->and(memoize($second, [1]))->toBe(21)
        ->and(memoize([$serviceA, 'calculate'], [1]))->toBe(11)
        ->and(memoize([$serviceB, 'calculate'], [1]))->toBe(21);
});

it('memoizer distinguishes separate reference captures from the same source', function () {
    $first = 10;
    $factory = static function (int &$capture): Closure {
        return static function () use (&$capture): int {
            return $capture;
        };
    };

    expect(memoize($factory($first)))->toBe(10);
    $second = 20;

    expect(memoize($factory($second)))->toBe(20);
});

it('flush_memoizers resets process lifetime memoization', function () {
    $runs = 0;
    $loader = function () use (&$runs): int {
        return ++$runs;
    };

    expect(memoize($loader))->toBe(1)
        ->and(memoize($loader))->toBe(1);
    flush_memoizers();
    expect(memoize($loader))->toBe(2);
});

it('memoize trait caches values within object', function () {
    $inst = new class
    {
        use MemoizeTrait;

        public int $count = 0;

        /**
         * @throws \RuntimeException
         */
        public function next(): int
        {
            $value = $this->memoize(__METHOD__, fn (): int => ++$this->count);
            if (!is_int($value)) {
                throw new \RuntimeException('Expected an integer memoized value.');
            }

            return $value;
        }
    };

    expect($inst->next())->toBe(1)
        ->and($inst->next())->toBe(1)
        ->and($inst->count)->toBe(1);
});

it('keeps global and per-object memoization buckets bounded', function () {
    $memoizer = Memoizer::instance();
    $reflection = new ReflectionClass($memoizer);
    $staticCache = $reflection->getProperty('staticCache');
    $objectCache = $reflection->getProperty('objectCache');
    $seed = [];
    for ($index = 0; $index < 2_048; $index++) {
        $seed['seed-' . $index] = $index;
    }
    $staticCache->setValue($memoizer, $seed);

    $object = new stdClass();
    $weakMap = $objectCache->getValue($memoizer);
    if (!$weakMap instanceof \WeakMap) {
        throw new \RuntimeException('Expected the object memoization map.');
    }
    $weakMap[$object] = $seed;

    $memoizer->get('strlen', ['fresh']);
    $memoizer->getFor($object, 'strlen', ['fresh']);

    $static = $staticCache->getValue($memoizer);
    $perObject = $weakMap[$object];
    if (!is_array($static)) {
        throw new \RuntimeException('Expected memoization buckets.');
    }
    expect($static)->toHaveCount(2_048)
        ->and($perObject)->toHaveCount(2_048)
        ->and(array_key_exists('seed-0', $static))->toBeFalse()
        ->and(array_key_exists('seed-0', $perObject))->toBeFalse();
});


it('same-line closures remain distinct', function () {
    [$first, $second] = [static fn(): string => 'first', static fn(): string => 'second'];

    expect(memoize($first))->toBe('first')
        ->and(memoize($second))->toBe('second')
        ->and(memoize($first))->toBe('first');
    $memoizer = memoize();
    if (!$memoizer instanceof Memoizer) {
        throw new \RuntimeException('Expected a memoizer instance.');
    }
    expect($memoizer->stats()['hits'])->toBe(1);
});

it('memoizer type-tags object string and resource parameters', function () {
    $object = new stdClass();
    $objectToken = 'stdClass#1';
    $resource = fopen('php://memory', 'rb');
    if (!is_resource($resource)) {
        throw new \RuntimeException('Unable to open resource fixture.');
    }

    $identity = static fn(mixed $value): string => get_debug_type($value);

    expect(memoize($identity, [$object]))->toBe('stdClass')
        ->and(memoize($identity, [$objectToken]))->toBe('string')
        ->and(memoize($identity, [$resource]))->toBe('resource (stream)')
        ->and(memoize($identity, ['res:stream#' . (int) $resource]))->toBe('string');

    fclose($resource);
});

it('per-object memoization does not retain collected owners', function () {
    $owner = new stdClass();
    $reference = WeakReference::create($owner);

    expect(remember($owner, static fn(): string => 'value'))->toBe('value');
    unset($owner);
    gc_collect_cycles();

    expect($reference->get())->toBeNull();
});


it('memoizer fingerprints recursive closure captures without traversing their graphs', function () {
    $recursive = [];
    $recursive['self'] = &$recursive;
    $arrayClosure = static fn(): int => count($recursive);

    $selfClosure = static function () use (&$selfClosure): string {
        return 'self:' . get_debug_type($selfClosure);
    };

    $left = static function () use (&$right): string {
        return 'right:' . get_debug_type($right);
    };
    $right = static function () use (&$left): string {
        return 'left:' . get_debug_type($left);
    };

    expect(memoize($arrayClosure))->toBe(1)
        ->and(memoize($arrayClosure))->toBe(1)
        ->and(memoize($selfClosure))->toBe('self:Closure')
        ->and(memoize($selfClosure))->toBe('self:Closure')
        ->and(memoize($left))->toBe('right:Closure')
        ->and(memoize($right))->toBe('left:Closure');
});

it('flushing an isolated memoizer does not invalidate another memoizer identity map', function () {
    $first = Memoizer::isolated();
    $second = Memoizer::isolated();
    $runs = 0;
    $callback = static function () use (&$runs): int {
        return ++$runs;
    };

    expect($first->get($callback))->toBe(1);
    $second->get(static fn(): string => 'other');
    $second->flush();

    expect($first->get($callback))->toBe(1)
        ->and($runs)->toBe(1);
});


it('once() caches null results without repeating callback side effects', function () {
    $runs = 0;
    $callback = static function () use (&$runs): mixed {
        $runs++;

        return null;
    };

    for ($attempt = 0; $attempt < 3; $attempt++) {
        expect(once($callback))->toBeNull();
    }

    expect($runs)->toBe(1);
});

it('memoizer distinguishes named argument bindings with the same values', function (): void {
    $memoizer = memoize();
    if (!$memoizer instanceof Memoizer) {
        throw new \RuntimeException('Expected a memoizer instance.');
    }
    $callback = static fn(int $left, int $right): int => $left - $right;
    $owner = new stdClass();
    expect($memoizer->get($callback, ['left' => 1, 'right' => 2]))->toBe(-1)
        ->and($memoizer->get($callback, ['right' => 1, 'left' => 2]))->toBe(1)
        ->and($memoizer->getFor($owner, $callback, ['left' => 1, 'right' => 2]))->toBe(-1)
        ->and($memoizer->getFor($owner, $callback, ['right' => 1, 'left' => 2]))->toBe(1)
        ->and($memoizer->get($callback, ['left' => 1, 'right' => 2]))->toBe(-1);
});

it('keeps the first committed memoized result across interleaved computations', function (bool $perObject): void {
    $memo = Memoizer::isolated();
    $owner = new stdClass();
    $fetch = static fn(Closure $callback): mixed => $perObject
        ? $memo->getFor($owner, $callback)
        : $memo->get($callback);
    $runs = 0;
    $work = static function () use (&$runs): int {
        $value = ++$runs;
        if ($value === 1) {
            Fiber::suspend();
        }

        return $value;
    };

    $older = new Fiber(fn(): mixed => $fetch($work));
    $older->start();
    expect($older->isSuspended())->toBeTrue()
        ->and($fetch($work))->toBe(2);
    $older->resume();

    expect($older->getReturn())->toBe(1)
        ->and($fetch($work))->toBe(2)
        ->and($runs)->toBe(2);
})->with([false, true]);

it('does not restore values when a suspended memoized computation crosses a flush', function (bool $perObject): void {
    $memo = Memoizer::isolated();
    $owner = new stdClass();
    $fetch = static fn(Closure $callback): mixed => $perObject
        ? $memo->getFor($owner, $callback)
        : $memo->get($callback);
    $runs = 0;
    $work = static function () use (&$runs): int {
        $value = ++$runs;
        if ($value === 1) {
            Fiber::suspend();
        }

        return $value;
    };
    $reader = new Fiber(fn(): mixed => $fetch($work));
    $reader->start();
    $memo->flush();
    $reader->resume();

    expect($reader->getReturn())->toBe(1)
        ->and($fetch($work))->toBe(2)
        ->and($fetch($work))->toBe(2);
})->with([false, true]);

it('retains distinct in-flight computations in the same object bucket', function (): void {
    $memo = Memoizer::isolated();
    $owner = new stdClass();
    $first = static function (): string {
        Fiber::suspend();

        return 'first';
    };
    $runs = 0;
    $second = static function () use (&$runs): int {
        return ++$runs;
    };
    $reader = new Fiber(fn(): mixed => $memo->getFor($owner, $first));
    $reader->start();
    expect($memo->getFor($owner, $second))->toBe(1);
    $reader->resume();

    expect($reader->getReturn())->toBe('first')
        ->and($memo->getFor($owner, $second))->toBe(1);
});

it('can bound object buckets and reuse capacity after an owner is released', function (): void {
    $memo = Memoizer::isolated(maxEntries: 1, maxObjectBuckets: 1);
    $first = new stdClass();
    $second = new stdClass();
    $runs = 0;
    $work = static function () use (&$runs): int {
        return ++$runs;
    };
    expect($memo->getFor($first, $work))->toBe(1)
        ->and($memo->getFor($first, $work))->toBe(1)
        ->and($memo->getFor($second, $work))->toBe(2)
        ->and($memo->getFor($second, $work))->toBe(3);
    unset($first);

    expect($memo->getFor($second, $work))->toBe(4)
        ->and($memo->getFor($second, $work))->toBe(4);
});

it('retains an owner reachable from its cached value until the memoizer flushes', function (): void {
    $memoizer = Memoizer::isolated();
    $owner = new stdClass();
    $ref = WeakReference::create($owner);
    $producer = static fn(): object => $owner;
    expect($memoizer->getFor($owner, $producer))->toBe($owner);
    unset($owner, $producer);

    expect($ref->get())->toBeInstanceOf(stdClass::class);
    $memoizer->flush();
    expect($ref->get())->toBeNull();
});

it('memoizer retries after an exception and retains the successful result', function (): void {
    $memoizer = Memoizer::isolated();
    $calls = 0;
    $producer = static function () use (&$calls): string {
        if (++$calls === 1) {
            throw new \RuntimeException('temporary failure');
        }

        return 'recovered';
    };
    expect(fn(): mixed => $memoizer->get($producer))->toThrow(\RuntimeException::class, 'temporary failure')
        ->and($memoizer->get($producer))->toBe('recovered')
        ->and($memoizer->get($producer))->toBe('recovered')
        ->and($calls)->toBe(2);
});

test('isolated memoization expires both scalar and object-owned entries', function (): void {
    $memo = Memoizer::isolated(ttlSeconds: 0.1);
    $owner = new stdClass();
    $calls = 0;
    $load = static function () use (&$calls): ?int {
        ++$calls;

        return $calls === 1 ? null : $calls;
    };
    expect($memo->get($load))->toBeNull()
        ->and($memo->get($load))->toBeNull()
        ->and($memo->getFor($owner, $load))->toBe(2)
        ->and($memo->getFor($owner, $load))->toBe(2);
    usleep(150_000);
    expect($memo->get($load))->toBe(3)->and($memo->getFor($owner, $load))->toBe(4);
});

test('explicit memoization identities are scoped by their arguments and owner', function (): void {
    $memo = Memoizer::isolated();
    $owner = new stdClass();
    $actual = static fn(int $id): int => $id * 2;
    $unused = static fn(int $id): int => $id * 9;
    expect($memo->get($actual, [2], identity: 'report'))->toBe(4)
        ->and($memo->get($unused, [2], identity: 'report'))->toBe(4)
        ->and($memo->get($unused, [3], identity: 'report'))->toBe(27)
        ->and($memo->getFor($owner, $unused, [2], identity: 'report'))->toBe(18)
        ->and($memo->get($actual, [2]))->toBe(4);
});

test('memoized values share one byte budget across static and weak object buckets', function (): void {
    $memo = Memoizer::isolated(maxRetainedBytes: 96);
    $owner = new stdClass();
    $load = static fn(): string => str_repeat('a', 64);
    $other = static fn(): string => str_repeat('b', 64);

    expect($memo->getFor($owner, $load, identity: 'first'))->toBe($load())
        ->and($memo->getFor($owner, $other, identity: 'first'))->toBe($load())
        ->and($memo->get($other, identity: 'second'))->toBe($other())
        ->and($memo->get($load, identity: 'second'))->toBe($load());

    $reference = WeakReference::create($owner);
    unset($owner);

    expect($reference->get())->toBeNull()
        ->and($memo->get($other, identity: 'second'))->toBe($other())
        ->and($memo->get($load, identity: 'second'))->toBe($other());
    $memo->flush();
    expect($memo->get($load, identity: 'second'))->toBe($load())
        ->and($memo->get($other, identity: 'second'))->toBe($load());
});

test('memoized byte admission preserves native data and skips graphs with mutable references', function (): void {
    $memo = Memoizer::isolated(maxRetainedBytes: 256);
    $data = ['names' => ['north', 'south'], 'known' => null];
    expect($memo->get(static fn(): array => $data, identity: 'data'))->toBe($data)
        ->and($memo->get(static fn(): array => [], identity: 'data'))->toBe($data);

    $recursive = [];
    $recursive['self'] = &$recursive;
    $value = 1;
    $withReference = [&$value];
    expect($memo->get(static fn(): array => $recursive, identity: 'cycle'))->toBeArray()
        ->and($memo->get(static fn(): array => ['new'], identity: 'cycle'))->toBe(['new'])
        ->and($memo->get(static fn(): array => $withReference, identity: 'reference'))->toBe([1])
        ->and($memo->get(static fn(): array => ['new'], identity: 'reference'))->toBe(['new']);

    $object = new stdClass();
    expect($memo->get(static fn(): object => $object, identity: 'object'))->toBe($object)
        ->and($memo->get(static fn(): ?object => null, identity: 'object'))->toBeNull()
        ->and(fn() => Memoizer::isolated(maxRetainedBytes: 0))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => Memoizer::isolated(ttlSeconds: 1.0, cacheFailures: true, maxRetainedBytes: 256))
        ->toThrow(\InvalidArgumentException::class);
});

test('entry-count eviction and observed expiry release memoization byte charges', function (): void {
    $load = static fn(): string => str_repeat('a', 64);
    $other = static fn(): string => str_repeat('b', 64);
    $memo = Memoizer::isolated(maxEntries: 1, maxRetainedBytes: 165);
    $memo->get($load, identity: 'first');
    $memo->get($load, identity: 'next');
    expect($memo->get($load, identity: 'third'))->toBe($load())
        ->and($memo->get($other, identity: 'third'))->toBe($load());

    $expiring = Memoizer::isolated(ttlSeconds: 0.1, maxRetainedBytes: 96);
    $expiring->get($load, identity: 'first');
    usleep(150_000);
    expect($expiring->get($other, identity: 'first'))->toBe($other())
        ->and($expiring->get($load, identity: 'first'))->toBe($other());
});

test('trait memoization preserves entries and clear boundaries across suspended producers', function (string $overlap, string $expected): void {
    $memo = new class {
        use MemoizeTrait;

        public function read(string $key, callable $producer): mixed
        {
            return $this->memoize($key, $producer);
        }

        public function clear(?string $key = null): void
        {
            $this->memoizeClear($key);
        }
    };
    $new = static fn(): string => 'new';
    $pending = new Fiber(fn(): mixed => $memo->read('value', static function (): string {
        Fiber::suspend();

        return 'old';
    }));
    $pending->start();

    match ($overlap) {
        'publish' => $memo->read('value', $new),
        'key' => $memo->clear('value'),
        'all' => $memo->clear(),
        'unrelated' => $memo->clear('other'),
        'failure' => expect(fn(): mixed => $memo->read('value', static fn(): never => throw new \RuntimeException('producer failed')))
            ->toThrow(\RuntimeException::class),
        default => throw new \RuntimeException('Unexpected interleaving.'),
    };

    $pending->resume();
    expect($pending->getReturn())->toBe('old')
        ->and($memo->read('value', $new))->toBe($expected);
})->with([
    'first result already published' => ['publish', 'new'],
    'key cleared' => ['key', 'new'],
    'all keys cleared' => ['all', 'new'],
    'different key cleared' => ['unrelated', 'old'],
    'peer producer failed' => ['failure', 'old'],
]);

test('expiring memoization respects overlapping publication and flush', function (?int $maxRetainedBytes): void {
    $memo = Memoizer::isolated(ttlSeconds: 30.0, maxRetainedBytes: $maxRetainedBytes);
    $owner = new stdClass();
    $pause = static function (): string {
        Fiber::suspend();

        return 'older';
    };
    $newer = static fn(): string => 'newer';

    $first = new Fiber(fn(): mixed => $memo->getFor($owner, $pause, identity: 'shared'));
    $first->start();
    expect($memo->getFor($owner, $newer, identity: 'shared'))->toBe('newer');
    $first->resume();
    expect($first->getReturn())->toBe('older')
        ->and($memo->getFor($owner, $newer, identity: 'shared'))->toBe('newer');

    $second = new Fiber(fn(): mixed => $memo->get($pause, identity: 'flush'));
    $second->start();
    $memo->flush();
    $second->resume();
    expect($second->getReturn())->toBe('older')
        ->and($memo->get($newer, identity: 'flush'))->toBe('newer');
})->with([null, 96]);

test('finite memoized failure caching preserves thrown instances and propagates cancellation', function (): void {
    $memo = Memoizer::isolated(ttlSeconds: 30.0, cacheFailures: true);
    $calls = 0;
    $failure = new \RuntimeException('source unavailable');
    $load = static function () use (&$calls, $failure): never {
        ++$calls;

        throw $failure;
    };
    expect(fn(): mixed => $memo->get($load))->toThrow($failure)
        ->and(fn(): mixed => $memo->get($load))->toThrow($failure)
        ->and($calls)->toBe(1);
    $cancelCalls = 0;
    $cancel = static function () use (&$cancelCalls): never {
        ++$cancelCalls;

        throw new \Infocyph\Runwire\Exception\CancelledException(
            \Infocyph\Runwire\Runtime\Enum\CancellationReason::DEADLINE_EXCEEDED,
        );
    };
    expect(fn(): mixed => $memo->get($cancel))->toThrow(\Infocyph\Runwire\Exception\CancelledException::class)
        ->and(fn(): mixed => $memo->get($cancel))->toThrow(\Infocyph\Runwire\Exception\CancelledException::class)
        ->and($cancelCalls)->toBe(2)
        ->and(fn() => Memoizer::isolated(cacheFailures: true))->toThrow(\InvalidArgumentException::class);
});
