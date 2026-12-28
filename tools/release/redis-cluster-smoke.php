<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\AtomicCacheInterface;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Counter\AtomicCounters;
use Infocyph\CacheLayer\Counter\Exception\AtomicCounterException;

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

$cache = Cache::redisCluster('release-cluster', $seeds);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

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

fwrite(STDOUT, "CacheLayer real Redis Cluster smoke passed.\n");
