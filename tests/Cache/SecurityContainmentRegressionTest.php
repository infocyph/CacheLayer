<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache;

use Infocyph\CacheLayer\Cache\Adapter\ArrayCacheAdapter;
use Infocyph\CacheLayer\Cache\Adapter\PdoCacheAdapter;
use Infocyph\CacheLayer\Cache\Adapter\SharedMemoryCacheAdapter;
use Infocyph\CacheLayer\Cache\Adapter\TieredCacheAdapter;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Cache\Lock\FileLockProvider;
use Infocyph\CacheLayer\Cache\Tiering\TieredPoolFactory;
use Infocyph\CacheLayer\Counter\AtomicCounters;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Node\Adapter\NodeCacheAdapter;
use Infocyph\CacheLayer\Node\Adapter\NodeSqliteCacheAdapter;
use Infocyph\CacheLayer\Node\Connection\NodeSqliteConnection;
use Infocyph\CacheLayer\Node\Exception\NodeCacheConfigurationException;
use Infocyph\CacheLayer\Node\Exception\NodeCacheStorageException;
use Infocyph\CacheLayer\Node\NodeCacheConfig;
use Infocyph\CacheLayer\Serializer\ClosureSerializer;
use Infocyph\CacheLayer\Serializer\SignedClosureSerializer;
use Infocyph\CacheLayer\Support\RedisConnection;
use FilesystemIterator;
use LogicException;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionParameter;
use RuntimeException;
use SensitiveParameter;
use Throwable;

test('adapter policy is immutable from the first facade binding', function () {
    $adapter = new ArrayCacheAdapter('shared-policy');
    $key = random_bytes(32);
    new Cache($adapter, options: new CacheOptions(allowObjects: false, integrityKey: $key));

    expect(fn() => new Cache(
        $adapter,
        options: new CacheOptions(allowObjects: true, integrityKey: random_bytes(32)),
    ))->toThrow(LogicException::class);

    expect(fn() => new Cache(
        $adapter,
        options: new CacheOptions(allowObjects: false, integrityKey: $key),
    ))->not->toThrow(LogicException::class);
});

test('node SQLite cache preserves caller-owned transactions', function () {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE business_rows (id INTEGER PRIMARY KEY, value TEXT NOT NULL)');

    $adapter = new NodeSqliteCacheAdapter($pdo, 'node-transaction');
    $item = $adapter->createItem('cache-key')->set('cache-value');

    $pdo->beginTransaction();
    $pdo->exec("INSERT INTO business_rows (value) VALUES ('business-value')");

    expect(fn() => $adapter->saveMany([$item]))
        ->toThrow(NodeCacheStorageException::class)
        ->and($pdo->inTransaction())->toBeTrue()
        ->and(\Infocyph\CacheLayer\Tests\Support\CacheFixture::countRows($pdo, 'SELECT COUNT(*) FROM business_rows'))->toBe(1);

    $pdo->rollBack();
});

test('filesystem adapters reject a symlinked namespace root', function () {
    foreach ([
        'file' => static fn(string $namespace, string $base): Cache => Cache::file($namespace, $base),
        'php-files' => static fn(string $namespace, string $base): Cache => Cache::phpFiles($namespace, $base),
    ] as $label => $factory) {
        $base = sys_get_temp_dir() . '/cachelayer-symlink-' . $label . '-' . bin2hex(random_bytes(4));
        $target = sys_get_temp_dir() . '/cachelayer-symlink-target-' . $label . '-' . bin2hex(random_bytes(4));
        mkdir($base, 0700, true);
        mkdir($target, 0700, true);
        $link = $base . DIRECTORY_SEPARATOR . 'cache_attacker';
        expect(symlink($target, $link))->toBeTrue();

        try {
            expect(fn() => $factory('attacker', $base))->toThrow(RuntimeException::class);
        } finally {
            if (is_link($link)) {
                unlink($link);
            }
            if (is_dir($target)) {
                rmdir($target);
            }
            if (is_dir($base)) {
                rmdir($base);
            }
        }
    }
});

test('file cache reads reject linked data, linked tags, and unsigned state in strict mode', function (): void {
    foreach (['file' => '.cache', 'phpFiles' => '.php'] as $factory => $suffix) {
        $base = sys_get_temp_dir() . '/cachelayer-leaf-' . bin2hex(random_bytes(4));
        $strict = Cache::$factory('leaf', $base, new CacheOptions(failOpen: false));
        $open = Cache::$factory('leaf', $base, new CacheOptions(failOpen: true));
        $root = $base . '/cache_leaf';

        try {
            expect($strict->setTagged('entry', 'cached', ['group']))->toBeTrue();
            foreach ([
                $root . '/data/' . hash('xxh128', 'entry') . $suffix,
                $root . '/meta/' . hash('xxh128', 'group') . '.generation',
            ] as $leaf) {
                $saved = $leaf . '.regular';
                expect(rename($leaf, $saved))->toBeTrue();

                try {
                    expect(symlink($saved, $leaf))->toBeTrue()
                        ->and(fn(): mixed => $strict->get('entry'))->toThrow(CacheBackendException::class)
                        ->and($open->get('entry', 'fallback'))->toBe('fallback');
                } finally {
                    if (is_link($leaf)) {
                        unlink($leaf);
                    }
                    rename($saved, $leaf);
                }
            }
            expect($strict->get('entry'))->toBe('cached');

            $signed = Cache::$factory('leaf', $base, new CacheOptions(integrityKey: random_bytes(32), failOpen: false));
            $atomic = $signed->atomic() ?? throw new RuntimeException('Expected filesystem atomic capability.');
            expect($signed->get('absent', 'missing'))->toBe('missing')
                ->and(fn(): mixed => $signed->get('entry'))->toThrow(CacheBackendException::class)
                ->and(fn(): iterable => $signed->getMultiple(['absent', 'entry']))->toThrow(CacheBackendException::class)
                ->and(fn(): bool => $atomic->setIfAbsent('entry', 'replacement'))->toThrow(CacheBackendException::class)
                ->and(fn(): bool => $atomic->compareAndSet('entry', 'cached', 'replacement'))->toThrow(CacheBackendException::class)
                ->and(fn(): mixed => $atomic->getAndDelete('entry'))->toThrow(CacheBackendException::class)
                ->and($open->get('entry'))->toBe('cached')
                ->and($signed->set('entry', null))->toBeTrue()
                ->and($atomic->getAndDelete('entry', 'missing'))->toBeNull();
        } finally {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo) {
                    throw new \UnexpectedValueException('Unexpected filesystem iterator entry.');
                }
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($base);
        }
    }
});

test('Redis DSN errors never echo credentials', function () {
    $secret = 'audit-password';
    $dsn = 'redis://user:' . $secret . '@localhost/not-a-database';

    $previous = ini_set('zend.exception_ignore_args', '0');

    try {
        RedisConnection::connect($dsn);
    } catch (Throwable $failure) {
        for ($current = $failure; $current instanceof Throwable; $current = $current->getPrevious()) {
            expect($current->getMessage())->not->toContain($secret)
                ->and($current->getMessage())->not->toContain($dsn);
        }
        expect((string) $failure)->not->toContain($secret)
            ->and((string) $failure)->not->toContain($dsn);

        return;
    } finally {
        if ($previous !== false) {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }
    \PHPUnit\Framework\Assert::fail('Expected invalid Redis DSN.');
});

test('secret-bearing public parameters are marked sensitive', function () {
    $parameters = [
        [CacheOptions::class, '__construct', 'integrityKey'],
        [CacheOptions::class, '__construct', 'previousIntegrityKeys'],
        [Cache::class, 'redis', 'dsn'],
        [Cache::class, 'valkey', 'dsn'],
        [Cache::class, 'mongodb', 'uri'],
        [Cache::class, 'pdo', 'dsn'],
        [Cache::class, 'pdo', 'password'],
        [Cache::class, 'tiered', 'tiers'],
        [PdoCacheAdapter::class, '__construct', 'dsn'],
        [PdoCacheAdapter::class, '__construct', 'password'],
        [AtomicCounters::class, 'redis', 'dsn'],
        [AtomicCounters::class, 'valkey', 'dsn'],
        [SignedClosureSerializer::class, '__construct', 'key'],
        [ClosureSerializer::class, 'signed', 'key'],
        [RedisConnection::class, 'connect', 'dsn'],
        [TieredPoolFactory::class, 'fromArray', 'tiers'],
    ];

    foreach ($parameters as [$class, $method, $parameter]) {
        $reflection = new ReflectionParameter([$class, $method], $parameter);
        expect($reflection->getAttributes(SensitiveParameter::class))->not->toBeEmpty();
    }
});

test('recursive payloads fail within bounded subprocess resources', function () {
    expect(function_exists('proc_open'))->toBeTrue();

    $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');
    expect($autoload)->not->toBeFalse();

    $script = tempnam(sys_get_temp_dir(), 'cachelayer-recursion-');
    expect($script)->not->toBeFalse();

    $code = <<<'PHP'
<?php
require %s;

use Infocyph\CacheLayer\Cache\Adapter\CachePayloadCodec;
use Infocyph\CacheLayer\Cache\CacheOptions;

$codec = new CachePayloadCodec(new CacheOptions(
    integrityKey: random_bytes(32),
    maxPayloadBytes: 4096,
    allowClosures: false,
    allowObjects: false,
));

$direct = [];
$direct['self'] =& $direct;

$mutualA = [];
$mutualB = [];
$mutualA['b'] =& $mutualB;
$mutualB['a'] =& $mutualA;

foreach ([$direct, $mutualA] as $value) {
    try {
        $codec->encode($value, null);
        exit(10);
    } catch (InvalidArgumentException) {
    }
}

$record = [
    'format' => 2,
    'encoding' => 'native',
    'value' => &$direct,
    'expires' => null,
    'tags' => [],
    'namespace' => null,
];
$serialized = serialize($record);
$plain = 'cl2:' . $serialized;
$signed = 'cl2-sig:' . hash_hmac('sha256', $plain, 'bounded-secret') . ':' . $plain;
$compressed = 'cl2-gz:' . base64_encode(gzencode($serialized));

if ($codec->decode($signed) !== null) {
    exit(11);
}

$unsigned = new CachePayloadCodec(new CacheOptions(
    maxPayloadBytes: 4096,
    allowClosures: false,
    allowObjects: false,
));
if ($unsigned->decode($plain) !== null || $unsigned->decode($compressed) !== null) {
    exit(12);
}

$deep = 'leaf';
for ($index = 0; $index < 256; ++$index) {
    $deep = [$deep];
}
try {
    $unsigned->encode($deep, null);
    exit(13);
} catch (InvalidArgumentException) {
}

exit(0);
PHP;

    file_put_contents($script, sprintf($code, var_export($autoload, true)));
    $command = escapeshellarg(PHP_BINARY)
        . ' -d memory_limit=32M -d max_execution_time=3 '
        . escapeshellarg($script);
    $process = proc_open(
        $command,
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('Unable to launch codec isolation subprocess.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    unlink($script);

    expect($status)->toBe(0, trim((string) $stdout . "\n" . (string) $stderr));
});

test('file atomic consumption reports deletion failure instead of returning the value', function () {
    expect(DIRECTORY_SEPARATOR)->not->toBe('\\');

    foreach ([
        'file' => static fn(string $base, CacheOptions $options): Cache
            => Cache::file('consume', $base, $options),
        'php-files' => static fn(string $base, CacheOptions $options): Cache
            => Cache::phpFiles('consume', $base, $options),
    ] as $label => $factory) {
        $base = sys_get_temp_dir() . '/cachelayer-consume-' . $label . '-' . bin2hex(random_bytes(4));
        $strict = $factory($base, new CacheOptions(failOpen: false));
        expect($strict->set('token', 'usable'))->toBeTrue();

        $data = $base . DIRECTORY_SEPARATOR . 'cache_consume' . DIRECTORY_SEPARATOR . 'data';
        expect(chmod($data, 0500))->toBeTrue();

        try {
            expect(fn() => $strict->atomic()?->getAndDelete('token', 'missing'))
                ->toThrow(\Infocyph\CacheLayer\Exceptions\CacheBackendException::class);
        } finally {
            chmod($data, 0700);
        }

        expect($strict->get('token'))->toBe('usable');
        $strict->clear();

        $open = $factory($base, new CacheOptions(failOpen: true));
        expect($open->set('token', 'usable'))->toBeTrue();
        expect(chmod($data, 0500))->toBeTrue();

        try {
            expect($open->atomic()?->getAndDelete('token', 'missing'))->toBe('missing');
        } finally {
            chmod($data, 0700);
        }

        expect($open->get('token'))->toBe('usable');
        $open->clear();

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo) {
                throw new \UnexpectedValueException('Unexpected filesystem iterator entry.');
            }
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($base);
    }
});

test('composite adapters preflight policy conflicts without partial binding', function () {
    $strict = new CacheOptions(allowObjects: false, allowClosures: false, integrityKey: random_bytes(32));
    $permissive = new CacheOptions(allowObjects: true, allowClosures: true);

    $tierFirst = new ArrayCacheAdapter('tier-first');
    $tierConflict = new ArrayCacheAdapter('tier-conflict');
    new Cache($tierConflict, options: $strict);

    $tiered = new TieredCacheAdapter([$tierFirst, $tierConflict]);
    expect(fn() => new Cache($tiered, options: $permissive))
        ->toThrow(LogicException::class)
        ->and(fn() => new Cache($tierFirst, options: $strict))
        ->not->toThrow(LogicException::class);

    $connection = new PDO('sqlite::memory:');
    $l1 = new ArrayCacheAdapter('node-policy');
    $l2 = new NodeSqliteCacheAdapter($connection, 'node-policy');
    new Cache($l1, options: $strict);

    $node = new NodeCacheAdapter($l1, $l2, false);
    expect(fn() => new Cache($node, options: $permissive))
        ->toThrow(LogicException::class)
        ->and(fn() => new Cache($l2, options: $strict))
        ->not->toThrow(LogicException::class);
});

test('SQLite and file-lock owners reject symlinked path components', function () {
    expect(DIRECTORY_SEPARATOR)->not->toBe('\\')
        ->and(function_exists('symlink'))->toBeTrue();

    $base = sys_get_temp_dir() . '/cachelayer-path-trust-' . bin2hex(random_bytes(4));
    $target = $base . '/target';
    $link = $base . '/linked';
    mkdir($target, 0700, true);
    expect(symlink($target, $link))->toBeTrue();

    try {
        $config = new NodeCacheConfig(
            sqliteFile: $link . '/node.sqlite',
            namespace: 'path-trust',
            apcuEnabled: false,
        );
        expect(fn() => NodeSqliteConnection::create($config))
            ->toThrow(NodeCacheConfigurationException::class)
            ->and(fn() => Cache::sqlite('path-trust', $link . '/pdo.sqlite'))
            ->toThrow(RuntimeException::class);

        $locks = $base . '/locks';
        mkdir($locks, 0700);
        $targetFile = $base . '/lock-target';
        touch($targetFile);
        $lockPath = $locks . DIRECTORY_SEPARATOR . hash('xxh128', 'claim') . '.lock';
        expect(symlink($targetFile, $lockPath))->toBeTrue()
            ->and((new FileLockProvider($locks))->acquire('claim', 0.0))->toBeNull();
    } finally {
        if (is_link($base . '/locks/' . hash('xxh128', 'claim') . '.lock')) {
            unlink($base . '/locks/' . hash('xxh128', 'claim') . '.lock');
        }
        if (is_link($link)) {
            unlink($link);
        }
        foreach ([$base . '/lock-target', $base . '/locks'] as $path) {
            is_dir($path) ? rmdir($path) : (is_file($path) ? unlink($path) : null);
        }
        if (is_dir($target)) {
            rmdir($target);
        }
        if (is_dir($base)) {
            rmdir($base);
        }
    }
});

test('shared-memory token creation rejects a pre-created symlink', function () {
    expect(DIRECTORY_SEPARATOR)->not->toBe('\\')
        ->and(function_exists('symlink'))->toBeTrue()
        ->and(function_exists('shm_attach'))->toBeTrue();

    $namespace = 'token-' . bin2hex(random_bytes(4));
    $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR . 'cachelayer' . DIRECTORY_SEPARATOR . 'shared-memory';
    if (!is_dir($directory)) {
        mkdir($directory, 0700, true);
    }
    $target = tempnam(sys_get_temp_dir(), 'cachelayer-token-target-');
    if ($target === false) {
        throw new RuntimeException('Unable to create the shared-memory symlink target.');
    }
    $token = $directory . DIRECTORY_SEPARATOR . hash('xxh128', $namespace) . '.tok';
    expect(symlink($target, $token))->toBeTrue();

    try {
        expect(fn() => new SharedMemoryCacheAdapter($namespace))
            ->toThrow(RuntimeException::class);
    } finally {
        if (is_link($token)) {
            unlink($token);
        }
        if (is_file($target)) {
            unlink($target);
        }
    }
});
