.. _adapters.tiered:

Tiered Adapter (``tiered``)
===========================

Factory: ``Cache::tiered(array $tiers, bool $writeToL1 = true, ?CacheOptions $options = null, string $namespace = 'tiered', bool $authoritativeOnly = false, array $upperTierTtlSeconds = [], bool $promoteOnRead = true, ?callable $promoteKey = null, bool $sharedRecovery = false)``

Composes multiple PSR-6 pools into a tiered cache.

Behavior:

* writes are propagated to all tiers
* reads send only remaining misses to each later tier
* lower-tier hits are promoted upward in a batch
* these read-through behaviors apply to ordinary mode; authoritative-only mode
  bypasses all upper tiers

Typical layout:

* L1: in-memory (``ArrayCacheAdapter``)
* L2: network cache (``RedisCacheAdapter``)

Example:

.. code-block:: php

   use Infocyph\CacheLayer\Cache\Adapter\ArrayCacheAdapter;
   use Infocyph\CacheLayer\Cache\Adapter\RedisCacheAdapter;

   $cache = Cache::tiered([
       new ArrayCacheAdapter('l1'),
       new RedisCacheAdapter('l2'),
   ]);

Set ``upperTierTtlSeconds: [0 => 60]`` to limit a copy in tier zero to
60 seconds. Use zero-based upper-tier indexes and positive durations.
Each copy keeps the earlier of its existing expiration and that tier's
cap. The final tier keeps the original expiration. Set
``promoteOnRead: false`` to serve lower-tier hits without copying them
upward. Write-through behavior still follows ``writeToL1``.

Atomic operations are available when there is one atomic-capable pool, or
when constructing the tiered facade with ``authoritativeOnly: true``.
The latter initializes only the final descriptor and uses that pool for
reads and mutations. Configure every consumer of the coordination namespace
consistently. Ordinary multi-tier
read-through mode intentionally does not advertise atomic capability because
independent workers could return stale upper-tier values.

Within one tiered adapter instance, a mutation prevents earlier lower-tier
reads from promoting their results. If a promotion is already saving to an
upper tier during a mutation, later reads bypass the upper tiers until a
successful clear reconciles the adapter.

Use ``promoteKey`` to admit selected logical keys to read promotion. The
predicate receives the key and returns a boolean. A declined key still
returns the lower-tier hit. Single and bulk lookups use the same rule.
``promoteOnRead: false`` skips promotion and predicate calls. If the
predicate overlaps a mutation on the same facade, the earlier hit is
returned without promotion. Ordinary writes still follow ``writeToL1``.

With independent upper stores, use authoritative-only mode for reads that
must observe mutations by other instances. Keep ordinary tiering for
disposable cached values within their configured freshness window.

For a temporary upper-store outage, the host can call
``bypassUpperTierReads()`` on its tiered facade. New single and bulk reads use
the final pool and its normal expiration and failure policy. Upper-tier
promotion pauses. Writes continue to use the configured write policy.

Once the stores recover, ``reconcileUpperTiers()`` clears each disposable
upper pool and resumes normal reads after successful reconciliation. Use
dedicated upper namespaces in storage independent from the final pool. The
operation clears those upper namespaces and preserves the final pool. Failed
clears keep reads bypassed, and an overlapping promotion may require another
reconciliation. The host coordinates recovery with other facade instances
that use the same upper stores. Use authority-only mode for cross-instance
coordination that must observe every write.

To coordinate recovery for active peers, set ``sharedRecovery: true``
and ``writeToL1: false`` on every participant. Use a dedicated bounded
``ArrayCacheAdapter`` above one standalone Redis or Valkey authority.
All peers must use the same authority, database and adapter namespace with
raw phpredis connections that execute commands immediately. Each tier
lookup checks the shared recovery generation.
The host calls ``reconcileUpperTiers()`` to enable upper reads and
promotion on a new namespace, or after a successful
``bypassUpperTierReads()`` transition. Recovery rotates the generation so
old upper values, including late promotions, are ignored. Authority data
and expiration are preserved. Clearing the cache namespace disables shared
upper reads again until reconciliation. Use ordinary tiering for other
topologies and authority-only reads when every mutation must be observed.

Descriptor-based APCu and ScyllaDB tiers accept the ``'atomic_mode' => true`` descriptor option.
The final tier must expose the atomic capability; probe ``$cache->atomic()``.
