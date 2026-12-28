<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Memoize\OnceMemoizer;

beforeEach(function () {
    OnceMemoizer::instance()->flush();
});

it('caches repeated calls from the same caller', function () {
    $memoizer = OnceMemoizer::instance();
    $counter = 0;

    $run = function () use ($memoizer, &$counter): mixed {
        return $memoizer->once(function () use (&$counter): int {
            return ++$counter;
        });
    };

    $first = $run();
    $second = $run();

    expect($first)->toBe(1)
        ->and($second)->toBe(1)
        ->and($counter)->toBe(1);
});

it('isolates cache entries by caller context', function () {
    $counter = 0;

    $caller = new class
    {
        /** @throws LogicException */
        public function one(int &$counter): mixed
        {
            return OnceMemoizer::instance()->once(function () use (&$counter): int {
                return ++$counter;
            });
        }

        /** @throws LogicException */
        public function two(int &$counter): mixed
        {
            return OnceMemoizer::instance()->once(function () use (&$counter): int {
                return ++$counter;
            });
        }
    };

    $a1 = $caller->one($counter);
    $a2 = $caller->one($counter);
    $b1 = $caller->two($counter);
    $b2 = $caller->two($counter);

    expect($a1)->toBe(1)
        ->and($a2)->toBe(1)
        ->and($b1)->toBe(2)
        ->and($b2)->toBe(2)
        ->and($counter)->toBe(2);
});

it('keeps internal cache bounded', function () {
    $memoizer = OnceMemoizer::instance();
    $ref = new ReflectionClass(OnceMemoizer::class);
    $cacheProp = $ref->getProperty('cache');

    $seedCache = [];
    for ($i = 0; $i < 2048; $i++) {
        $key = 'seed-'.$i;
        $seedCache[$key] = $i;
    }

    $cacheProp->setValue($memoizer, $seedCache);

    $value = (function () use ($memoizer): mixed {
        return $memoizer->once(static fn (): string => 'fresh');
    })();

    $cache = $cacheProp->getValue($memoizer);
    if (!is_array($cache)) {
        throw new RuntimeException('Expected a memoization cache array.');
    }

    expect($value)->toBe('fresh')
        ->and(count($cache))->toBe(2048)
        ->and(array_key_exists('seed-0', $cache))->toBeFalse();
});

it('flush resets cache state', function () {
    $memoizer = OnceMemoizer::instance();
    $counter = 0;

    $run = function () use (&$counter, $memoizer): mixed {
        return $memoizer->once(function () use (&$counter): int {
            return ++$counter;
        });
    };

    $first = $run();
    $second = $run();
    $memoizer->flush();
    $third = $run();

    expect($first)->toBe(1)
        ->and($second)->toBe(1)
        ->and($third)->toBe(2)
        ->and($counter)->toBe(2);
});

it('does not cache a once value when the calculation crossed a flush', function (): void {
    $memoizer = OnceMemoizer::instance();
    $call = static fn(): mixed => $memoizer->once(static function (): int {
        Fiber::suspend();

        return 1;
    });
    $reader = new Fiber($call);
    $reader->start();
    $memoizer->flush();
    $reader->resume();

    $cache = new ReflectionProperty($memoizer, 'cache');
    expect($reader->getReturn())->toBe(1)
        ->and($cache->getValue($memoizer))->toBe([]);
});
