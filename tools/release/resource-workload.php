<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Memoize\Memoizer;
use Infocyph\CacheLayer\Node\NodeCache;
use Infocyph\CacheLayer\Node\NodeCacheConfig;

$backend = $argv[1] ?? '';
$seconds = (int) ($argv[2] ?? 0);
if ($seconds < 1) {
    throw new RuntimeException('Resource workload duration must be positive.');
}
$namespace = 'resource-gate-' . bin2hex(random_bytes(8));
$directory = sys_get_temp_dir() . '/' . $namespace;
$memcachedPort = getenv('IC_MEMCACHED_PORT');
$memcachedPort = in_array($memcachedPort, [false, ''], true) ? 11211 : (int) $memcachedPort;

$cache = match ($backend) {
    'memory' => Cache::memory($namespace),
    'redis' => Cache::redis($namespace, client: resourceRedisClient()),
    'memcached' => Cache::memcached($namespace, [['127.0.0.1', $memcachedPort, 0]]),
    'node' => NodeCache::create(new NodeCacheConfig($directory . '/node.sqlite', $namespace, apcuEnabled: false)),
    default => throw new RuntimeException('Unknown resource workload backend.'),
};

$keys = array_map(static fn(int $index): string => 'report-' . $index, range(0, 47));
$expected = ['state' => 'ready', 'count' => 3];
$values = array_fill_keys($keys, $expected);
$groups = array_chunk($keys, 8);
$resolver = static fn(): string => 'source';
$double = static fn(int $count): int => $count * 2;

try {
    if (!$cache->setMultiple($values, 600) || !$cache->setTagged('report-group', 'group', ['reports'], 600)) {
        throw new RuntimeException('Unable to seed the resource workload.');
    }
    $warmupEnd = hrtime(true) + 2_000_000_000;
    $stop = $warmupEnd + $seconds * 1_000_000_000;
    $requests = 0;
    $successful = 0;
    $latencies = [];
    $cpuStart = null;

    do {
        $start = hrtime(true);
        if ($start >= $warmupEnd) {
            $cpuStart ??= resourceCpuMicroseconds();
        }

        $requested = $groups[$requests % count($groups)];
        if (iterator_to_array($cache->getMultiple($requested)) !== array_fill_keys($requested, $expected)) {
            throw new RuntimeException('A bulk lookup returned an invalid result.');
        }
        $memo = Memoizer::isolated();
        foreach ($requested as $key) {
            if ($memo->get($double, [$values[$key]['count']]) !== 6) {
                throw new RuntimeException('The request memoizer returned an invalid result.');
            }
        }
        if ($cache->get('report-group') !== 'group'
            || $cache->remember('cached-source', $resolver, ttl: 600) !== 'source') {
            throw new RuntimeException('The request failed a cache read check.');
        }
        if ($requests % 8 === 0 && (!$cache->set('short', $requests, 20) || $cache->get('short') !== $requests)) {
            throw new RuntimeException('The request failed its write and read check.');
        }
        if ($requests % 64 === 0 && (!$cache->delete('short') || $cache->has('short'))) {
            throw new RuntimeException('The request failed its delete check.');
        }

        $end = hrtime(true);
        ++$requests;
        if ($cpuStart !== null) {
            ++$successful;
            if ($successful % 128 === 0) {
                $latencies[] = ($end - $start) / 1_000;
            }
        }
    } while ($end < $stop);

    $cpuEnd = resourceCpuMicroseconds();
    if ($successful < 1 || $cpuStart === null || $latencies === []) {
        throw new RuntimeException('The workload completed too few successful requests.');
    }
    sort($latencies);
    $last = (float) (count($latencies) - 1);
    $status = file_get_contents('/proc/self/status');
    if (!is_string($status) || preg_match('/^VmHWM:\s+(\d+) kB$/m', $status, $rss) !== 1) {
        throw new RuntimeException('Unable to measure Linux peak RSS.');
    }

    fwrite(STDOUT, json_encode([
        'requests' => $successful,
        'rpm' => $successful * 60_000_000_000 / ($end - $warmupEnd),
        'cpu_us_per_request' => ($cpuEnd - $cpuStart) / $successful,
        'p95_us' => $latencies[(int) floor($last * 0.95)],
        'p99_us' => $latencies[(int) floor($last * 0.99)],
        'peak_heap' => memory_get_peak_usage(true),
        'peak_rss_kib' => (int) $rss[1],
    ], JSON_THROW_ON_ERROR) . PHP_EOL);
} finally {
    if ($backend === 'memcached') {
        $cache->deleteMultiple([...$keys, 'report-group', 'cached-source', 'short']);
    }
    $cache->clear();
    unset($cache);
    if ($backend === 'node') {
        $files = glob($directory . '/*');
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
}

/** @throws RuntimeException */
function resourceRedisClient(): Redis
{
    $configuredPort = getenv('IC_REDIS_PORT');
    $port = $configuredPort === false || $configuredPort === '' ? 6379 : (int) $configuredPort;
    $password = getenv('IC_REDIS_PASSWORD');
    $client = new Redis();
    if (!$client->connect('127.0.0.1', $port, 1.0)
        || (is_string($password) && $password !== '' && !$client->auth($password))
        || !$client->select(14)) {
        throw new RuntimeException('Unable to establish the loopback benchmark connection.');
    }

    return $client;
}

/** @throws RuntimeException */
function resourceCpuMicroseconds(): int
{
    $usage = getrusage();
    if ($usage === false) {
        throw new RuntimeException('Unable to measure CPU usage.');
    }

    return 1_000_000 * (resourceUsageValue($usage['ru_utime.tv_sec'] ?? null)
        + resourceUsageValue($usage['ru_stime.tv_sec'] ?? null))
        + resourceUsageValue($usage['ru_utime.tv_usec'] ?? null)
        + resourceUsageValue($usage['ru_stime.tv_usec'] ?? null);
}

/** @throws RuntimeException */
function resourceUsageValue(mixed $value): int
{
    return is_int($value) ? $value : throw new RuntimeException('Resource usage returned an invalid counter.');
}
