<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Release;

use ErrorException;
use Fiber;
use Infocyph\CacheLayer\Cache\Adapter\AdapterValueNormalizer;
use Infocyph\CacheLayer\Cache\Adapter\RedisClusterCacheAdapter;
use Infocyph\CacheLayer\Cache\AtomicCacheInterface;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Counter\AtomicCounters;
use Infocyph\CacheLayer\Counter\Exception\AtomicCounterException;
use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Infocyph\CacheLayer\Support\RedisValueGuard;
use InvalidArgumentException;
use Redis;
use RedisCluster;
use RedisClusterException;
use RedisException;
use RuntimeException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$rawSeeds = getenv('CACHELAYER_REDIS_CLUSTER_SEEDS');
if (!is_string($rawSeeds) || $rawSeeds === '') {
    throw new RuntimeException('CACHELAYER_REDIS_CLUSTER_SEEDS is required.');
}

$seeds = array_values(array_filter(array_map(trim(...), explode(',', $rawSeeds))));
if (count($seeds) < 3) {
    throw new RuntimeException('Real Redis Cluster verification requires at least three seeds.');
}

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$rawReplicaPort = getenv('CACHELAYER_REDIS_CLUSTER_REPLICA_PORT');
$replicaPort = null;
if ($rawReplicaPort !== false) {
    if (preg_match('/^[0-9]{1,5}$/D', $rawReplicaPort) !== 1 || (int) $rawReplicaPort < 1 || (int) $rawReplicaPort > 65_535) {
        throw new InvalidArgumentException('Invalid loopback Redis Cluster replica port.');
    }
    $replicaPort = (int) $rawReplicaPort;
    $deadline = hrtime(true) + 20_000_000_000;
    foreach ($seeds as $seed) {
        $endpoint = parse_url('tcp://' . $seed);
        if ($endpoint === false || !isset($endpoint['host'], $endpoint['port'])) {
            throw new InvalidArgumentException('A Redis Cluster seed must include a host and port.');
        }
        $probe = new Redis();
        $assert($probe->connect($endpoint['host'], $endpoint['port'], 2.0), 'Could not inspect a Redis Cluster seed.');
        do {
            $slots = AdapterValueNormalizer::nullableArray($probe->rawCommand('CLUSTER', 'SLOTS')) ?? [];
            $known = array_any($slots, static fn(mixed $slot): bool => is_array($slot)
                && array_any(array_slice($slot, 3), static fn(mixed $node): bool => is_array($node) && ($node[1] ?? null) === $replicaPort));
            if ($known) {
                break;
            }
            usleep(50_000);
        } while (hrtime(true) < $deadline);
        $assert($known, 'The replica was missing from a Redis Cluster seed slot map.');
    }
}

$cache = Cache::redisCluster('release-cluster', $seeds);
$values = [];
for ($index = 0; $index < 64; ++$index) {
    $values['key-' . $index] = 'value-' . $index;
}

$assert($cache->setMultiple($values, 60), 'Redis Cluster bulk write failed.');
$read = $cache->getMultiple(array_keys($values));
$assert($read === $values, 'Redis Cluster bulk read did not preserve values across slots.');

$atomic = $cache->atomic();
if (!$atomic instanceof AtomicCacheInterface) {
    throw new RuntimeException('Redis Cluster atomic capability is unavailable.');
}
$assert($atomic->setIfAbsent('claim', 'first', 60), 'Redis Cluster first atomic claim failed.');
$assert(!$atomic->setIfAbsent('claim', 'second', 60), 'Redis Cluster duplicate atomic claim succeeded.');
$assert($atomic->compareAndSet('claim', 'first', 'replaced', 60), 'Redis Cluster compare-and-set failed.');
$assert($atomic->getAndDelete('claim', 'missing') === 'replaced', 'Redis Cluster atomic consume failed.');
$assert($atomic->getAndDelete('claim', 'missing') === 'missing', 'Redis Cluster atomic consume was not one-time.');

$assert($cache->setTagged('tagged', 'v1', ['group'], 60), 'Redis Cluster tagged write failed.');
$assert($cache->invalidateTag('group'), 'Redis Cluster tag invalidation failed.');
$assert($cache->get('tagged') === null, 'Redis Cluster stale tagged value survived invalidation.');

$assert($cache->clear(), 'Redis Cluster namespace clear failed.');
$assert($cache->get('key-1') === null, 'Redis Cluster clear did not rotate namespace generation.');

$clusterClient = new RedisCluster(null, $seeds, 2.0, 2.0);
$options = new CacheOptions(failOpen: false, integrityKey: random_bytes(32), rememberLockLeaseSeconds: 0.1, redisScriptCache: true);
$reader = Cache::redisCluster('release-cluster-fenced', client: $clusterClient, options: $options);
$writer = Cache::redisCluster('release-cluster-fenced', $seeds, options: $options);
$fencedAtomic = $writer->atomic() ?? throw new RuntimeException('Expected signed Redis Cluster atomic capability.');
$key = 'slot.7';
$tag = 'slot.12';

foreach (['write', 'delete', 'clear', 'tag', 'claim', 'consume'] as $mutation) {
    $writer->delete($key);
    $pending = new Fiber(fn(): mixed => $reader->rememberFenced($key, static function (): string {
        Fiber::suspend();

        return 'old';
    }, tags: [$tag]));
    $pending->start();
    $assert($pending->isSuspended() && $writer->get($key, 'missing') === 'missing', 'Redis Cluster exposed its pending reservation.');
    $changed = match ($mutation) {
        'write' => $writer->set($key, 'new', 60),
        'delete' => $writer->delete($key),
        'clear' => $writer->clear(),
        'tag' => $writer->invalidateTag($tag),
        'consume' => $fencedAtomic->getAndDelete($key, 'missing') === 'missing',
        default => $fencedAtomic->setIfAbsent($key, 'new', 60),
    };
    $assert($changed, 'Redis Cluster peer mutation failed.');
    $pending->resume();
    $expected = in_array($mutation, ['write', 'claim'], true) ? 'new' : 'missing';
    $assert($pending->getReturn() === 'old' && $reader->get($key, 'missing') === $expected, 'Redis Cluster published after a peer mutation.');
}

$writer->delete($key);
$old = new Fiber(fn(): mixed => $reader->rememberFenced($key, static fn(): mixed => Fiber::suspend()));
$old->start();
$assert($old->isSuspended(), 'Redis Cluster did not start the first leased resolver.');
usleep(200_000);
$owner = new Fiber(fn(): mixed => $writer->rememberFenced($key, static fn(): mixed => Fiber::suspend()));
$owner->start();
$assert($owner->isSuspended(), 'Redis Cluster did not replace the expired resolver.');
$old->resume('old');
$owner->resume('live');
$assert($reader->get($key) === 'live', 'A superseded Redis Cluster owner removed its replacement.');
$physical = 'release-cluster-fenced:{release-cluster-fenced-18}:d:' . $key;
$hash = AdapterValueNormalizer::nullableString($clusterClient->script($physical, 'LOAD', RedisValueGuard::READ_STRING_BATCH_SCRIPT))
    ?? throw new RuntimeException('Could not obtain the server identifier for the cached script.');
$assert($clusterClient->script($physical, 'FLUSH', 'SYNC') === true, 'Could not clear the test cluster script cache.');
$assert($reader->get($key) === 'live', 'Redis Cluster did not recover a script after NOSCRIPT.');
$assert(in_array($clusterClient->script($physical, 'EXISTS', $hash), [[true], [1]], true), 'Redis Cluster fallback did not re-cache the script at its slot owner.');
$writer->delete($key);

$assert($writer->setTagged($key, 'tagged', [$tag], 60), 'Redis Cluster tagged atomic fixture could not be written.');
$assert(!$fencedAtomic->setIfAbsent($key, 'replacement', 60), 'Redis Cluster conditional insert replaced a live tagged value.');
$assert(!$fencedAtomic->compareAndSet($key, 'tagged', 'replacement', 60), 'Redis Cluster comparison accepted a tagged value.');
$assert($fencedAtomic->getAndDelete($key) === 'tagged', 'Redis Cluster did not consume a live tagged value.');
$assert($writer->setTagged($key, 'tagged', [$tag], 60) && $writer->invalidateTag($tag), 'Failed to invalidate the tagged atomic fixture.');
$assert($fencedAtomic->getAndDelete($key, 'missing') === 'missing', 'Redis Cluster consumed a stale tagged result.');
$assert($fencedAtomic->setIfAbsent($key, 'replacement', 60), 'Redis Cluster could not claim the invalidated key.');
$writer->delete($key);

try {
    $reader->rememberFenced($key, static fn(): string => 'cross-slot', tags: ['other']);

    throw new RuntimeException('Redis Cluster accepted a cross-bucket fence.');
} catch (CacheInvalidArgumentException) {
    $assert($reader->get($key) === null, 'Redis Cluster wrote during a rejected cross-bucket fence.');
}

$unsigned = Cache::redisCluster('release-cluster-fenced', $seeds);
$assert($unsigned->set($key, 'unsigned', 60), 'Failed to create a strict-read fixture.');

try {
    $fencedAtomic->getAndDelete($key);

    throw new RuntimeException('Signed Redis Cluster atomics consumed an unsigned record.');
} catch (CacheBackendException) {
    $assert($unsigned->get($key) === 'unsigned', 'Signed Redis Cluster atomics removed a rejected record.');
}
$unsigned->delete($key);

$clusterClient->lPush($physical, 'wrong-type');
$strictUnsigned = Cache::redisCluster('release-cluster-fenced', $seeds, options: new CacheOptions(failOpen: false));
foreach ([$strictUnsigned->get(...), static fn(string $key): iterable => $strictUnsigned->getMultiple([$key])] as $read) {
    try {
        $read($key);

        throw new RuntimeException('Strict unsigned Redis Cluster cache accepted a wrong-type record.');
    } catch (CacheBackendException) {
        $assert($clusterClient->lIndex($physical, 0) === 'wrong-type', 'Strict Redis Cluster read modified a wrong-type record.');
    }
}

try {
    $fencedAtomic->compareAndSet($key, 'missing', 'replacement');

    throw new RuntimeException('Redis Cluster atomic comparison accepted an invalid native key type.');
} catch (CacheBackendException) {
    $assert($clusterClient->lIndex($physical, 0) === 'wrong-type', 'Redis Cluster replaced a wrong-type state.');
}
$clusterClient->del($physical);

$clusterClient->multi();
$clusterClient->set($physical, 'caller-value');
$readerAtomic = $reader->atomic() ?? throw new RuntimeException('Expected reader atomic capability.');

try {
    $readerAtomic->getAndDelete($key);

    throw new RuntimeException('Redis Cluster atomic consume entered a caller-owned transaction.');
} catch (CacheBackendException) {
    $assert($clusterClient->exec() === [true], 'Rejected Redis Cluster atomics modified the caller transaction.');
    $assert($clusterClient->get($physical) === 'caller-value', 'Rejected Redis Cluster atomics removed the caller value.');
}
$clusterClient->del($physical);

$counterClient = new RedisCluster(null, $seeds, 2.0, 2.0);
$counterClient->setOption(RedisCluster::OPT_SLAVE_FAILOVER, RedisCluster::FAILOVER_DISTRIBUTE);
$counters = AtomicCounters::redisCluster($counterClient, 'release-cluster');
$counterPeer = AtomicCounters::redisCluster(new RedisCluster(null, $seeds, 2.0, 2.0), 'release-cluster');
foreach (array_keys($values) as $key) {
    $assert($counters->increment($key, 2, 60)->initialized, 'Redis Cluster counter was not initialized.');
    $assert($counterPeer->decrement($key)->value === 1, 'Redis Cluster counter peer did not observe the initial value.');
    $assert($counters->get($key) === 1 && $counters->delete($key), 'Redis Cluster counter read or delete failed.');
}
$assert($counters->changeBounded('limit', 1, 2, 3) === null && $counters->get('limit') === null, 'A rejected increment created a counter.');
$assert($counters->changeBounded('limit', PHP_INT_MAX, 0, PHP_INT_MAX, 60)?->value === PHP_INT_MAX, 'Counter initialization lost precision.');
$assert($counterPeer->changeBounded('limit', 1, 0, PHP_INT_MAX) === null, 'Counter overflow did not respect the maximum.');
$assert(!$counterPeer->resetIfEquals('limit', PHP_INT_MAX - 1), 'A reset matched a different 64-bit value.');
$assert($counterPeer->resetIfEquals('limit', PHP_INT_MAX, PHP_INT_MIN), 'Conditional reset lost precision.');
$assert($counters->changeBounded('limit', -1, PHP_INT_MIN, PHP_INT_MAX) === null, 'Counter underflow did not respect the minimum.');
$assert($counters->get('limit') === PHP_INT_MIN, 'A rejected change modified the counter.');
$counterTtl = $counterClient->ttl('cachelayer:counter:release-cluster:limit');
$assert(is_int($counterTtl) && $counterTtl > 0 && $counterTtl <= 60, 'Conditional reset lost the fixed TTL.');
$assert($counterPeer->changeSliding('limit', PHP_INT_MAX, 120)->value === -1, 'Sliding increment lost precision.');
$slidingTtl = $counterClient->ttl('cachelayer:counter:release-cluster:limit');
$assert(is_int($slidingTtl) && $slidingTtl > 60 && $slidingTtl <= 120, 'Sliding increment did not renew the expiration.');
$assert($counters->delete('limit'), 'The bounded counter could not be deleted.');

$counterClient->lPush('cachelayer:counter:release-cluster:wrong-type', 'unexpected');
$rejected = false;

try {
    $counters->get('wrong-type');
} catch (AtomicCounterException) {
    $rejected = true;
}
$assert($rejected, 'Redis Cluster counter treated a wrong-type reply as a miss.');
$assert($counters->delete('wrong-type'), 'The wrong-type fixture could not be deleted.');

if ($replicaPort !== null) {
    $abrupt = getenv('CACHELAYER_REDIS_CLUSTER_PROMOTION') === 'abrupt';
    $replica = new Redis();
    $assert($replica->connect('127.0.0.1', $replicaPort, 2.0), 'Could not connect to the test replica.');
    $role = AdapterValueNormalizer::nullableArray($replica->role());
    $assert(($role[0] ?? null) === 'slave', 'Expected a replica before testing promotion.');
    $primaryPort = is_int($role[2] ?? null) ? $role[2] : 0;
    $primary = new Redis();
    $assert($primary->connect('127.0.0.1', $primaryPort, 2.0), 'Could not connect to the original primary.');
    $primaryId = AdapterValueNormalizer::nullableString($primary->rawCommand('CLUSTER', 'MYID'))
        ?? throw new RuntimeException('Could not identify the original primary.');

    $namespace = 'release-cluster-promotion';
    $promotionOptions = new CacheOptions(failOpen: false, integrityKey: random_bytes(32), redisScriptCache: true, rememberLockLeaseSeconds: 45.0);
    $beforePool = new RedisClusterCacheAdapter($namespace, client: $clusterClient);
    $before = new Cache($beforePool, options: $promotionOptions, namespace: $namespace);
    $promotionKey = null;
    $physicalKey = '';
    for ($index = 0; $index < 1_024; ++$index) {
        $key = 'promotion-' . $index;
        $bucket = hexdec(substr(hash('xxh3', $key), 0, 8)) % 128;
        $physicalKey = "$namespace:{{$namespace}-$bucket}:d:$key";
        if ($clusterClient->rawCommand($physicalKey, 'CLUSTER', 'MYID') === $primaryId) {
            $promotionKey = $key;

            break;
        }
    }
    if ($promotionKey === null) {
        throw new RuntimeException('Could not find a key served by the original primary.');
    }

    $assert($before->delete($promotionKey), 'Could not reset the promotion fixture.');
    $reservation = $beforePool->reserveFenced($promotionKey, [$promotionKey]);
    $marker = AdapterValueNormalizer::nullableString($primary->get($physicalKey))
        ?? throw new RuntimeException('The reservation was not stored on the original primary.');
    $replicated = AdapterValueNormalizer::intOrZero($clusterClient->rawCommand($physicalKey, 'WAIT', 1, 5_000));
    $assert($replicated >= 1, 'The reservation was not acknowledged by the replica.');
    if ($abrupt) {
        try {
            $primary->rawCommand('SHUTDOWN', 'NOSAVE');
        } catch (RedisException) {
            // A stopped primary can close the socket before returning a response.
        }
    } else {
        $assert(in_array($replica->rawCommand('CLUSTER', 'FAILOVER'), [true, 'OK'], true), 'The test replica refused graceful promotion.');
    }
    $limit = hrtime(true) + 25_000_000_000;
    do {
        $role = AdapterValueNormalizer::nullableArray($replica->role());
        $clusterInfo = AdapterValueNormalizer::nullableString($replica->rawCommand('CLUSTER', 'INFO'));
        $formerPrimaryRole = $abrupt ? null : AdapterValueNormalizer::nullableArray($primary->role());
        $promoted = ($role[0] ?? null) === 'master' && str_starts_with($clusterInfo ?? '', 'cluster_state:ok')
            && ($abrupt || ($formerPrimaryRole[0] ?? null) === 'slave');
        if ($promoted) {
            try {
                $promoted = $clusterClient->get($physicalKey) === $marker;
            } catch (RedisClusterException) {
                $promoted = false;
            }
            if ($promoted) {
                break;
            }
        }
        usleep(25_000);
    } while (hrtime(true) < $limit);
    $assert($promoted, 'The retained connection did not reach the promoted primary before the deadline.');
    $assert($replica->get($physicalKey) === $marker, 'The promoted primary lost the acknowledged reservation.');
    $assert($before->invalidateTag($promotionKey), 'Tag invalidation failed on the promoted primary.');
    $stale = new CacheItem($beforePool, $promotionKey)->set('before-promotion')->setTagGenerations($reservation['tags']);
    $beforePool->publishFenced($stale, $reservation);
    $assert($replica->get($physicalKey) === $marker, 'Publication replaced the reservation after tag invalidation on the promoted primary.');
    $beforePool->releaseFenced($promotionKey, $reservation);
    $assert($before->rememberFenced($promotionKey, static fn(): string => 'promoted', ttl: 60, tags: [$promotionKey]) === 'promoted', 'A new resolver could not publish after promotion.');
    $assert($before->get($promotionKey) === 'promoted', 'The published result was unreadable after promotion.');
}

fwrite(STDOUT, "CacheLayer real Redis Cluster smoke passed.\n");
