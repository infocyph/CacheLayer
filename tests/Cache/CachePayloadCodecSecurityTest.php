<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache;

use Infocyph\CacheLayer\Cache\Adapter\CachePayloadCodec;
use Closure;
use InvalidArgumentException;
use ReflectionProperty;
use stdClass;
use Infocyph\CacheLayer\Cache\Adapter\ArrayCacheAdapter;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;

test('payload codec signs and verifies identity-bound CacheLayer records', function () {
    $codec = new CachePayloadCodec(new CacheOptions(integrityKey: random_bytes(32)));

    $generation = bin2hex(random_bytes(16));
    $blob = $codec->encode(
        ['k' => 'v'],
        null,
        ['group' => $generation],
        storageIdentity: 'tenant',
        key: 'record',
    );
    expect(str_starts_with($blob, 'cl3-sig:'))->toBeTrue();

    $record = $codec->decode($blob, 'tenant', 'record');
    expect($record?->value)->toBe(['k' => 'v'])
        ->and($record?->tags)->toBe(['group' => $generation]);
});

test('payload codec rejects tampered signed payload', function () {
    $codec = new CachePayloadCodec(new CacheOptions(integrityKey: random_bytes(32)));
    $blob = $codec->encode('value', null, storageIdentity: 'tenant', key: 'record');

    expect($codec->decode($blob . 'x', 'tenant', 'record'))->toBeNull();
});

test('integrity rotation reads previous records and writes with the active key', function (): void {
    $oldKey = random_bytes(32);
    $activeKey = random_bytes(32);
    $old = new CachePayloadCodec(new CacheOptions(integrityKey: $oldKey));
    $active = new CachePayloadCodec(new CacheOptions(integrityKey: $activeKey));
    $rotated = new CachePayloadCodec(new CacheOptions(integrityKey: $activeKey, previousIntegrityKeys: [$oldKey]));
    $rollback = new CachePayloadCodec(new CacheOptions(integrityKey: $oldKey, previousIntegrityKeys: [$activeKey]));
    $oldRecord = $old->encode('old', null, storageIdentity: 'tenant', key: 'record');
    $newRecord = $rotated->encode('new', null, storageIdentity: 'tenant', key: 'record');

    expect($rotated->decode($oldRecord, 'tenant', 'record')?->value)->toBe('old')
        ->and($rotated->decode($oldRecord, 'other', 'record'))->toBeNull()
        ->and($rotated->decode($oldRecord, 'tenant', 'other'))->toBeNull()
        ->and($active->decode($oldRecord, 'tenant', 'record'))->toBeNull()
        ->and($active->decode($newRecord, 'tenant', 'record')?->value)->toBe('new')
        ->and($rollback->decode($newRecord, 'tenant', 'record')?->value)->toBe('new')
        ->and($old->decode($newRecord, 'tenant', 'record'))->toBeNull();
});

test('integrity rotation rejects invalid previous key lists', function (): void {
    $activeKey = random_bytes(32);
    $previousKey = random_bytes(32);

    expect(fn() => new CacheOptions(previousIntegrityKeys: [$previousKey]))
        ->toThrow(InvalidArgumentException::class);
    foreach ([['named' => $previousKey], [1], [''], [$activeKey], [$previousKey, $previousKey], array_fill(0, 5, $previousKey)] as $invalid) {
        expect(fn() => new CacheOptions(integrityKey: $activeKey, previousIntegrityKeys: $invalid))
            ->toThrow(InvalidArgumentException::class);
    }
});

test('signed codec rejects legacy unbound operation', function () {
    $codec = new CachePayloadCodec(new CacheOptions(integrityKey: random_bytes(32)));

    expect(fn() => $codec->encode('value', null))
        ->toThrow(InvalidArgumentException::class)
        ->and($codec->decode('cl2-sig:' . str_repeat('0', 64) . ':cl2:payload'))
        ->toBeNull();
});

test('cache treats a corrupted signed record as a miss and deletes it', function () {
    $adapter = new ArrayCacheAdapter('signed-cleanup');
    $cache = new Cache($adapter, options: new CacheOptions(integrityKey: random_bytes(32)));
    $cache->set('record', 'value');

    $store = new ReflectionProperty($adapter, 'store');
    $records = $store->getValue($adapter);
    if (!is_array($records) || !is_string($records['signed-cleanup:d:record'] ?? null)) {
        throw new \RuntimeException('Expected a signed cache record.');
    }
    $records['signed-cleanup:d:record'] .= 'tampered';
    $store->setValue($adapter, $records);

    expect($cache->get('record', 'fallback'))->toBe('fallback')
        ->and($store->getValue($adapter))->not->toHaveKey('signed-cleanup:d:record');
});

test('payload codec policies are isolated between instances', function () {
    $unsigned = new CachePayloadCodec();
    $signed = new CachePayloadCodec(new CacheOptions(integrityKey: random_bytes(32)));
    $blob = $unsigned->encode('value', null);

    expect($unsigned->decode($blob)?->value)->toBe('value')
        ->and($signed->decode($blob))->toBeNull()
        ->and($unsigned->decode($blob)?->value)->toBe('value');
});

test('native payload validation applies object policy to nested leaves on reads and writes', function (): void {
    $permissive = new CachePayloadCodec(new CacheOptions(allowObjects: true));
    $strict = new CachePayloadCodec();
    $value = ['outer' => ['object' => new stdClass()]];
    $blob = $permissive->encode($value, null);

    expect($permissive->decode($blob)?->value)->toEqual($value)
        ->and($strict->decode($blob))->toBeNull()
        ->and(fn(): string => $strict->encode($value, null))
        ->toThrow(InvalidArgumentException::class, 'Object cache values are disabled');
});

test('long-running cache instances do not leak serialization policy', function () {
    $strict = Cache::memory('strict-worker', new CacheOptions(allowObjects: false));
    $permissive = Cache::memory('permissive-worker', new CacheOptions(allowObjects: true));

    expect($strict->set('object', new stdClass()))->toBeFalse()
        ->and($permissive->set('object', new stdClass()))->toBeTrue()
        ->and($permissive->get('object'))->toBeInstanceOf(stdClass::class)
        ->and($strict->set('scalar', 'still-valid'))->toBeTrue()
        ->and($strict->get('scalar'))->toBe('still-valid');
});

test('weak map enforces object and closure policies without serializing references', function () {
    $strict = Cache::weakMap('strict-weak', new CacheOptions(allowObjects: false, allowClosures: false));
    $closuresOnly = Cache::weakMap('closure-weak', new CacheOptions(allowObjects: false, allowClosures: true));
    $closure = static fn(): string => 'retained';

    expect($strict->set('object', new stdClass()))->toBeFalse()
        ->and($strict->set('closure', $closure))->toBeFalse()
        ->and($closuresOnly->set('object', new stdClass()))->toBeFalse()
        ->and($closuresOnly->set('closure', $closure))->toBeTrue()
        ->and($closuresOnly->get('closure'))->toBe($closure);
});

test('payload codec delegates only top-level closures to special serialization', function () {
    $codec = new CachePayloadCodec(new CacheOptions(allowClosures: true));
    $blob = $codec->encode(static fn(int $value): int => $value + 1, null);
    $closure = $codec->decode($blob)?->value;
    $resource = fopen('php://memory', 'r+');
    if ($resource === false) {
        throw new \RuntimeException('Unable to open memory stream for the codec test.');
    }
    try {
        if (!$closure instanceof Closure) {
            throw new \RuntimeException('The codec did not restore the closure.');
        }
        expect($closure(4))->toBe(5)
            ->and(fn(): string => $codec->encode(['nested' => static fn(): int => 1], null))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn(): string => $codec->encode($resource, null))
            ->toThrow(InvalidArgumentException::class);
    } finally {
        fclose($resource);
    }
});

test('payload codec can disable closure serialization per cache instance', function () {
    $codec = new CachePayloadCodec(new CacheOptions(allowClosures: false));

    expect(fn() => $codec->encode(static fn(): int => 1, null))
        ->toThrow(InvalidArgumentException::class);
});

test('payload codec bounds decompressed payload size', function () {
    $writer = new CachePayloadCodec(new CacheOptions(compressionThreshold: 1, compressionLevel: 9));
    $compressed = $writer->encode(str_repeat('A', 8_192), null);
    $reader = new CachePayloadCodec(new CacheOptions(maxPayloadBytes: 512, compressionThreshold: 1));

    expect(str_starts_with($compressed, 'cl2-gz:'))->toBeTrue()
        ->and($reader->decode($compressed))->toBeNull();
});

test('compression keeps a plain record when the base64 envelope would be larger', function (): void {
    $value = hash('sha256', 'compression-crossover-fixture', true) . str_repeat('a', 24);
    $key = random_bytes(32);
    $plain = new CachePayloadCodec(new CacheOptions(integrityKey: $key));
    $plainRecord = $plain->encode($value, null, storageIdentity: 'fixture', key: 'record');
    $codec = new CachePayloadCodec(new CacheOptions(
        integrityKey: $key,
        maxPayloadBytes: strlen($plainRecord),
        compressionThreshold: 1,
    ));

    expect($codec->encode($value, null, storageIdentity: 'fixture', key: 'record'))->toBe($plainRecord)
        ->and($codec->decode($plainRecord, 'fixture', 'record')?->value)->toBe($value);
});

test('payload codec rejects unknown markers and record format versions', function () {
    $codec = new CachePayloadCodec();
    $current = $codec->encode('value', null);
    $unknown = str_replace('s:6:"format";i:2;', 's:6:"format";i:3;', $current);

    expect($codec->decode('imx-gz:payload'))->toBeNull()
        ->and($codec->decode('imx-sig-v1:payload'))->toBeNull()
        ->and($codec->decode($unknown))->toBeNull()
        ->and($codec->decode($current)?->value)->toBe('value');
});


test('payload traversal rejects wide graphs before exceeding the node budget', function () {
    $codec = new CachePayloadCodec(new CacheOptions(maxPayloadBytes: 8 * 1024 * 1024));
    $supported = array_fill(0, 65_535, 'x');
    $tooWide = array_fill(0, 65_536, 'x');

    $blob = $codec->encode($supported, null);
    expect($codec->decode($blob)?->value)->toBe($supported)
        ->and(fn() => $codec->encode($tooWide, null))
        ->toThrow(InvalidArgumentException::class, 'traversal budget');

    $serialized = serialize([
        'format' => 2,
        'encoding' => 'native',
        'value' => $tooWide,
        'expires' => null,
        'tags' => [],
        'namespace' => null,
    ]);

    expect(strlen($serialized))->toBeLessThan(8 * 1024 * 1024)
        ->and($codec->decode('cl2:' . $serialized))->toBeNull();
});

test('payload traversal budgets tag metadata independently', function () {
    $codec = new CachePayloadCodec(new CacheOptions(maxPayloadBytes: 8 * 1024 * 1024));
    $generation = str_repeat('a', 32);
    $supported = array_fill(0, 65_535, $generation);
    $tooWide = array_fill(0, 65_536, $generation);

    $blob = $codec->encode('value', null, $supported);
    expect($codec->decode($blob)?->value)->toBe('value')
        ->and(fn() => $codec->encode('value', null, $tooWide))
        ->toThrow(InvalidArgumentException::class, 'traversal budget');

    $serialized = serialize([
        'format' => 2,
        'encoding' => 'native',
        'value' => 'value',
        'expires' => null,
        'tags' => $tooWide,
        'namespace' => null,
    ]);

    expect(strlen($serialized))->toBeLessThan(8 * 1024 * 1024)
        ->and($codec->decode('cl2:' . $serialized))->toBeNull();
});

test('payload traversal rejects recursive and over-deep graphs safely', function () {
    $codec = new CachePayloadCodec();
    $recursive = [];
    $recursive['self'] = &$recursive;

    expect(fn() => $codec->encode($recursive, null))
        ->toThrow(InvalidArgumentException::class, 'Recursive array references');

    $deep = 'leaf';
    for ($depth = 0; $depth < 130; ++$depth) {
        $deep = [$deep];
    }

    expect(fn() => $codec->encode($deep, null))
        ->toThrow(InvalidArgumentException::class, 'nesting depth');
});

test('accepted value depth round-trips through the complete record envelope', function (bool $signed, bool $compressed, int $depth, mixed $leaf): void {
    $value = $leaf;
    for ($index = 0; $index < $depth; ++$index) {
        $value = [$value];
    }
    $options = new CacheOptions(
        integrityKey: $signed ? random_bytes(32) : null,
        compressionThreshold: $compressed ? 1 : null,
        failOpen: false,
    );
    $codec = new CachePayloadCodec($options);
    $cache = Cache::memory('depth-boundary', $options);

    if ($depth <= 128) {
        $encoded = $codec->encode($value, null, storageIdentity: 'depth-boundary', key: 'nested');
        expect($codec->decode($encoded, 'depth-boundary', 'nested')?->value)->toBe($value)
            ->and($cache->set('nested', $value))->toBeTrue()
            ->and($cache->get('nested'))->toBe($value);

        return;
    }

    expect(fn() => $codec->encode($value, null))->toThrow(InvalidArgumentException::class, 'nesting depth')
        ->and(fn() => $cache->set('nested', $value))->toThrow(\Infocyph\CacheLayer\Exceptions\CacheBackendException::class);
})->with([false, true])->with([false, true])->with([127, 128, 129])->with(['scalar leaf' => ['leaf'], 'empty array leaf' => [[]]]);


test('payload codec rejects malformed namespace and tag generations', function (mixed $invalid) {
    $codec = new CachePayloadCodec();
    $record = [
        'format' => 2,
        'encoding' => 'native',
        'value' => null,
        'expires' => null,
        'tags' => [],
        'namespace' => null,
    ];

    expect($codec->decode('cl2:' . serialize(array_replace($record, ['namespace' => $invalid]))))
        ->toBeNull()
        ->and($codec->decode('cl2:' . serialize(array_replace($record, ['tags' => ['group' => $invalid]]))))
        ->toBeNull();
})->with([
    'empty' => [''],
    'short hex' => [str_repeat('a', 31)],
    'long hex' => [str_repeat('a', 33)],
    'non-hex' => [str_repeat('z', 32)],
    'integer' => [123],
    'array' => [[]],
]);

test('payload codec preserves valid uppercase generations and null values', function () {
    $codec = new CachePayloadCodec();
    $generation = str_repeat('AB', 16);
    $record = $codec->decode($codec->encode(null, null, ['group' => $generation], $generation));

    if ($record === null) {
        throw new \RuntimeException('Expected the codec to restore the valid record.');
    }
    expect($record->value)->toBeNull()
        ->and($record->namespaceGeneration)->toBe($generation)
        ->and($record->tags)->toBe(['group' => $generation]);
});
