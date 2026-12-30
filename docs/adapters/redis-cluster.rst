.. _adapters.redis_cluster:

========================================
Redis Cluster Adapter (``redisCluster``)
========================================

Factory:

``Cache::redisCluster(string $namespace = 'default', array $seeds = ['127.0.0.1:6379'], float $timeout = 1.0, float $readTimeout = 1.0, bool $persistent = false, ?object $client = null)``

Requirements:

* RedisCluster support via phpredis 6.3.0 or later, or
* injected client exposing ``get``, ``set``, ``setex``, ``del``, ``exists``,
  ``incr``, ``mget``, ``mset``, and ``eval``

Highlights:

* 128 fixed hash-tag buckets for cross-slot-safe grouped operations
* expiring bulk writes use per-bucket ``MULTI`` transactions, supported by
  phpredis RedisCluster without pipeline-mode warnings
* namespace clear replaces each opaque bucket generation
* no permanent key index, stale membership, or cluster-wide scan
* atomic ``setIfAbsent()``, ``compareAndSet()``, and ``getAndDelete()`` through
  the cache facade's optional atomic capability
* atomic operations keep each data key and its bucket-generation key in the
  same Redis Cluster hash slot and use generation-aware Lua scripts
* ``compareAndSet()`` checks the current bucket generation and exact observed
  raw blob in the same Lua execution after PHP ``===`` logical comparison
* tagged ``compareAndSet()`` is rejected because tag-generation keys are
  separate metadata and cannot join that same conditional replacement

Atomic capability
-----------------

``Cache::redisCluster(...)->atomic()`` returns an atomic capability when the
adapter is available. ``setIfAbsent()`` provides one-winner conditional insert
with TTL, ``compareAndSet()`` conditionally advances one existing live value,
and ``getAndDelete()`` consumes a value at most once. All three operations
honor the current bucket generation so a namespace clear cannot resurrect,
replace, or consume stale state.

Use dedicated untagged coordination keys for these primitives. If a backend
failure must be distinguishable from an ordinary conditional miss, construct
the cache with ``failOpen: false``.

During slot migration, phpredis follows Redis ``ASK`` and ``MOVED`` replies.
If the data and generation keys are temporarily split between primaries,
Redis can reject a multi-key read. Strict mode reports that failed batch as a
backend exception. The default mode uses the caller's fallback. Reads recover
once the relevant keys reside on the same primary.

With ``CacheOptions(redisScriptCache: true)``, native cluster clients obtain
the identifier with ``SCRIPT LOAD`` and route ``EVALSHA`` to the slot owner. A confirmed
``NOSCRIPT`` retries with ``EVAL`` on that slot, including after a script
flush or promotion. Grant these commands in the Redis ACL. An ambiguous
transport failure follows the configured backend failure policy.

Fenced resolution
-----------------

``rememberFenced()`` supports untagged keys and tags that share the key's
CacheLayer bucket. It requires a native phpredis client that executes
commands immediately, reads primaries, and has serializer, compression and
additional key prefixes disabled. Other tag sets are rejected before the
resolver runs. The bucket generation, lease owner, and tag generations are
checked together in the publishing script. A peer write, delete, clear, or
tag invalidation revokes the older publication. Use one consistent group of
peers across deployment changes. The native smoke keeps the connection open
through graceful promotion and primary shutdown. Each seed must advertise
the replica in its slot map before the client opens. If phpredis reports
incomplete master data, open a client against the converged topology.
After the replica has
acknowledged a reservation, the promoted primary rechecks the lease and tag
generations before publishing. Durability of unacknowledged writes during
abrupt failover depends on Redis replication.

Native cache and counter construction reject phpredis versions older than
6.3.0 because phpredis 6.2.0 can terminate the PHP process during redirection
after promotion. A transport failure during a mutation can hide a committed
write. Strict mode reports a backend exception and CacheLayer avoids replaying
the mutation. A confirmed ``NOSCRIPT`` is safe to reload and execute.

With ``failOpen: false`` and an integrity key, conditional operations reject
invalid records before replacing or consuming them. A namespace that contains
unsigned records needs to be cleared or migrated before enabling this mode.

Example
-------

.. code-block:: php

   use Infocyph\CacheLayer\Cache\Cache;

   $cache = Cache::redisCluster(
       'checkout',
       ['10.0.0.11:6379', '10.0.0.12:6379', '10.0.0.13:6379'],
   );

   $cache->set('cart.token.abc', ['items' => 3], 1200);

   $atomic = $cache->atomic();
   $advanced = $atomic?->compareAndSet('checkout.state.42', 'pending', 'paid', 300);
