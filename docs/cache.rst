.. _cache:

Cache facade
============

``Infocyph\CacheLayer\Cache\Cache`` implements PSR-6, PSR-16, ``ArrayAccess``,
``AuthenticationStateCacheInterface``, and ``AtomicCacheProviderInterface``. It
adds generation-tagged records, native bulk operations, bounded stampede
protection, optional atomic coordination, tiering, metrics, and per-instance
payload policy.

Factories
---------

The supported factories are ``memory()``, ``weakMap()``, ``nullStore()``,
``apcu()``, ``file()``, ``phpFiles()``, ``sharedMemory()``, ``redis()``,
``valkey()``, ``redisCluster()``, ``memcached()``, ``pdo()``, ``sqlite()``,
``mongodb()``, ``scylla()``, and ``tiered()``.

There are no compatibility aliases or runtime namespace/directory setters.
Configuration is fixed when the cache is constructed.

Bounded array cache
-------------------

``Cache::memory()`` accepts optional positive limits for ``maxEntries``,
``maxRetainedBytes`` and ``maxTagGenerations``. The first two limits make the
pool disposable and disable atomic mutations and authentication-state locking.
An admitted write evicts entries in order of their last successful write.
Reads do not change that order. A single record larger than the byte limit is
rejected before eviction. The byte count includes only stored encoded records.
Use ``CacheOptions(maxDeferredEntries: ...)`` to cap the pending queue separately.

Tag metadata uses its own limit. At capacity, existing tag generations can
still be read and rotated. Operations that need additional tags fail without
evicting existing metadata. Clearing the cache empties entries and tag metadata.
With all limits omitted, ``memory()`` keeps its existing capacity and atomic behavior.

Keys, namespaces, tags, and TTL
-------------------------------

Keys, tags, and namespaces are 1--64 characters from ``A-Z``, ``a-z``, ``0-9``,
``_``, ``.``, and ``-``. Namespaces are validated without normalization, so
distinct inputs can never collapse into one cache. A namespace is configuration,
not a prefix encoded into the logical key. For example, use
``Cache::redis('mytm', ...)->get('user')`` rather than ``get('mytm:user')``.
The ``:`` character remains reserved by PSR-6/PSR-16 and is rejected at the
public cache-key boundary; adapters compose namespace/data/metadata prefixes
internally. Bulk input is completely validated before mutation.

Zero or negative TTL deletes an ordinary cache entry. Atomic claim/replace TTLs
instead treat a non-positive resolved TTL as a no-op and return ``false``.
Atomic TTLs accept relative integer seconds, ``DateInterval``, or an absolute
``DateTimeInterface``.

Tags are stored as opaque 128-bit generation snapshots inside each record.
Invalidation replaces generations; a read fetches all required generations in
one batch and rejects the whole record on a missing or mismatched generation.
Consequently, evicted metadata cannot make an old tagged record valid again.

Bulk behavior
-------------

``getMultiple()``, ``setMultiple()``, and ``deleteMultiple()`` call the native
adapter batch contract. ``saveDeferred()`` queues items and ``commit()`` uses
the same native bulk persistence path. Metrics distinguish batch operation
count from key count.

Set ``CacheOptions(maxBatchKeys: 200)`` to cap the number of keys submitted
in a facade batch, including duplicates. The facade rejects an oversized
array or stops reading an oversized iterable before sending any data to the
backend. Use ``null`` for the default uncapped facade. The deferred queue
has its own limit.

Set ``CacheOptions(maxDeferredEntries: 1000)`` to cap each built-in adapter's
deferred queue by distinct pending keys. When the queue is full,
``saveDeferred()`` returns ``false`` for a new key. An existing pending key
can still be replaced. A successful commit frees the entries it flushed.
Set ``CacheOptions(maxDeferredBytes: 1_048_576)`` to also cap queued encoded
payloads. The adapter encodes a detached snapshot during ``saveDeferred()``
and rejects admission if the new total exceeds the budget. Replacing a
pending value releases the previous value's charge. Deferred reads and commit
decode snapshots with the configured cache codec. The budget covers the
encoded payloads held in the queue. Entries, metadata, and temporary codec
memory have separate costs.

``get()`` defaults
------------------

A callable PSR-16 default is returned unchanged. It is never executed or
cached. Use ``remember()`` for explicit computation:

.. code-block:: php

   $value = $cache->remember(
       'report.daily',
       fn () => buildDailyReport(),
       ttl: 60,
       tags: ['reports'],
   );

The remember path is get, miss, lock, recheck, resolve, save, and release. Lock
waiting is bounded and cache hits perform no lock operation.
The built-in polling lock providers use a monotonic deadline between acquisition
attempts. A zero wait allows one immediate attempt. The retry deadline does not
interrupt a synchronous backend call in progress.

Use ``CacheOptions`` to set ``rememberLockWaitSeconds`` and
``rememberLockLeaseSeconds``. The defaults are five seconds of wait and a
30-second lease, used for both acquisition and renewal. Set
``rememberTtlJitterPercent`` to an integer from 0 to 100 to cap TTL reduction
on publication. ``0`` disables jitter and ``null`` preserves the default 8%
policy with at least one second of jitter range for TTLs above one second.

Resolving a batch of keys
~~~~~~~~~~~~~~~~~~~~~~~~~

``rememberMultiple()`` accepts up to 1,000 requested keys and performs one
initial bulk read. It calls the resolver with each distinct key that still
misses after the ordinary per-key lock and recheck.

.. code-block:: php

   $reports = $cache->rememberMultiple(
       ['report.daily', 'report.weekly'],
       fn (string $key) => buildReport($key),
       ttl: 60,
       tags: ['reports'],
   );

The returned iterable follows ``getItems()`` key handling, including
numeric strings. Cached ``null`` counts as a hit. To cache an expected
missing result, return ``null`` and choose an appropriate TTL. Use
``has()`` when calling ``get()`` elsewhere and you need to distinguish a
cached ``null`` from a miss. Resolver exceptions propagate immediately.
Entries successfully cached earlier in the batch remain available.

Freshness policies
~~~~~~~~~~~~~~~~~~

``rememberFresh()`` applies separate refresh and expiration deadlines to the
key. Reuse the same policy settings whenever you access a key through this
method. ``freshTtl`` is measured in seconds from publication. After it elapses,
the next call refreshes the value. ``hardTtl`` is the stored expiration and
takes precedence over serving a stale value. These TTLs are exact at
second-level precision and bypass ``remember()`` jitter.

.. code-block:: php

   use Infocyph\CacheLayer\Cache\FreshnessPolicy;

   $policy = new FreshnessPolicy(freshTtl: 60, hardTtl: 180, negativeTtl: 10);
   $report = $cache->rememberFresh('report.daily', $loadReport, $policy, tags: ['reports']);

Pass a ``scheduleRefresh`` callback to serve a still-live value while handing
refresh work to the host. The callback receives the logical key and a refresh
closure. Return ``true`` after accepting the work, or ``false`` to refresh
inline. Use a bounded host queue and let it control any coalescing. A queued
refresh rechecks the entry under its per-key lock and skips expired, deleted,
already refreshed, or contended entries. Run the closure in an application
scope suitable for the resolver and report its failures through the host.

Pass ``allowStaleOn: fn (Throwable $error): bool => ...`` to permit a still-live
hit after an accepted resolver failure. The cache rechecks the entry and its
tags before using the fallback. The original failure propagates when the
entry is gone or expired. Runwire cancellation propagates directly.

``negativeTtl`` gives ``null`` results their own expiration, during which they
count as fresh hits. Use ``0`` to skip storing ``null``. The default ``null``
setting gives all results the same freshness policy. A non-expiring hit stays
fresh until invalidated or replaced.

Set ``earlyRefreshSeconds`` to open a probabilistic refresh window before the
fresh deadline. The chance of refresh rises as the deadline approaches.
With ``adaptive: true``, a reusable policy instance adjusts that chance using
the smoothed duration of successful resolver calls. The estimate stays on
that policy instance. Use separate instances for workloads with materially
different resolver costs.

Fenced resolution
~~~~~~~~~~~~~~~~~

Use ``rememberFenced()`` on a non-evicting array cache shared by Fibers, on
Node Cache with APCu disabled and a shared local SQLite file, or on standalone
Redis and Valkey.

.. code-block:: php

   $value = $cache->rememberFenced(
       'report.summary',
       $loadSummary,
       ttl: 300,
       tags: ['reports'],
   );

Publication requires the original reservation, its live lease, and
the captured tag generations. Deleting the key, clearing the cache, or
writing a newer value prevents an older resolver from saving its result.
The older caller still receives the value it computed.

An active reservation for the key or the 128-resolver limit per adapter
raises ``CacheBackendException`` before another resolver starts.
Reservations use ``rememberLockLeaseSeconds`` and release when the call exits.
Array leases use a process-local monotonic clock. SQLite leases use local
wall-clock time and cover distinct connections to the same file and namespace.
SQLite keeps the reservation in the entry's existing row, so successful
deletes, clears, and writes revoke it across processes. Expired SQLite
reservations can be reclaimed on the next resolution or pruned by maintenance.

For standalone Redis and Valkey, peers must use the same primary, database,
namespace and payload integrity configuration. Use phpredis clients with
serialization, compression and additional key prefixes disabled. Upgrade all
participating cache readers before enabling fenced resolution in a namespace.
Keep the client outside caller-owned transactions and pipelines.
The reservation occupies the data key, has a native TTL, and appears as a miss
on ordinary reads. Redis checks the exact reservation and captured tag
generations in the same script that publishes the result. Resolver leases use
server expiry, so an old resolver cannot publish after eviction or expiry.
See :doc:`adapters/redis` for the connection and scripting requirements.

Atomic coordination capability
------------------------------

Atomic coordination is optional. Probe the facade instead of inspecting an
adapter class:

.. code-block:: php

   $atomic = $cache->atomic();
   if ($atomic === null) {
       throw new RuntimeException('This cache backend is not atomic-capable.');
   }

   if (!$atomic->setIfAbsent('webhook.claim.42', true, 300)) {
       // A live claim already exists, or fail-open backend handling returned
       // the conditional fallback.
   }

   $advanced = $atomic->compareAndSet(
       'workflow.state.42',
       'pending',
       'running',
       300,
   );

   $state = $atomic->getAndDelete('oauth.state.42');

``setIfAbsent()`` stores the complete encoded value and TTL as one conditional
backend operation. Exactly one concurrent claimant can succeed within the
backend's consistency domain. ``compareAndSet()`` replaces an existing live
logical value only when it matches the expected value with PHP strict equality
(``===``). Absence is distinct from a cached ``null`` value, so use
``setIfAbsent()`` when absence itself is the condition. ``getAndDelete()``
returns and consumes one live value as one atomic backend operation. CacheLayer
never implements these methods as public ``has()/get()`` followed by
``set()/delete()``.

``coordinationCapabilities()`` reports the effective atomic adapter and its
consistency domain. Its ``atomic`` entry is ``null`` when the configured cache
does not expose an atomic capability. For a delegating pool, the descriptor
identifies the adapter that performs the operation. The ``lock`` entry reports
the configured provider, its effective provider after fallback, its domain,
and whether ownership uses an expiring lease. Custom backends report an
adapter- or provider-defined domain. The descriptor reads local configuration
and describes the operation's scope. The application still configures and
qualifies its deployment topology.

The supported facade backends are:

==========================  ===========  ======================================================
Backend                     Atomic       Consistency domain
==========================  ===========  ======================================================
Array memory                yes          one PHP process / adapter instance
WeakMap                     yes          one PHP process / adapter instance
Shared memory               yes          one host / shared SysV segment
Redis / Valkey              yes          authoritative Redis-compatible store
Redis Cluster               yes          stable CacheLayer hash-slot bucket
MongoDB                     yes          authoritative MongoDB collection
Memcached                   yes          authoritative Memcached CAS domain
PDO: SQLite                 yes          supplied SQLite database
PDO: PostgreSQL             yes          supplied PostgreSQL database
PDO: MySQL / MariaDB        yes          transactional InnoDB database
File / PHP files            yes          reliable filesystem lock domain
APCu                        opt-in       shared APCu segment and local lock domain
PDO: other drivers          no           no portable transaction/locking contract
ScyllaDB / Cassandra        opt-in       dedicated untagged LWT namespace
Tiered cache                conditional  single atomic pool or authoritative-only final tier
Node cache                  conditional  SQLite-only configuration
Null store                  no           non-authoritative sink
==========================  ===========  ======================================================

Array atomic mutations recheck the observed record after user-defined encoding
and decoding callbacks can yield. A conditional operation can miss if another
operation changes the entry while a callback is running.

Memcached uses native CAS tokens for replacement. Atomic consume linearizes by
CAS-replacing the value with an internal short-lived tombstone; ordinary reads
treat the tombstone as a miss, while ``setIfAbsent()`` can immediately reclaim
it through CAS. The tombstone is never exposed as a logical cache value.

File and PHP-file stores use deterministic per-key ``flock()`` files. Ordinary
``save()`` and ``deleteItem()`` mutations take the same key lock as atomic
operations, while reads remain lock-free over atomic rename replacement. Their
atomic guarantee therefore applies only inside a filesystem domain where
``flock()`` semantics are reliable.

PDO atomic capability is driver-qualified. SQLite uses an immediate writer
transaction; PostgreSQL and MySQL/MariaDB use transactional row locking plus
conflict-safe inserts. Other PDO drivers return no atomic capability rather than
claiming a cross-driver guarantee. Atomic PDO operations require ownership of
the PDO transaction and reject execution inside an already-active caller
transaction. Classified transaction aborts and contention are retried only
within the owned atomic transaction, subject to bounded attempts and retry
scheduling. MySQL/MariaDB cache tables must use InnoDB. See :doc:`adapters/pdo`
for the exact retry policy and migration requirements.

Use dedicated, untagged keys for portable replay claims, nonces, challenges,
state transitions, one-time state, and similar coordination. Tag invalidation
is a separate cache coordination mechanism and is not part of the portable
atomic linearization boundary. Redis/Valkey, Redis Cluster, MongoDB, and
Memcached reject ``compareAndSet()`` on tagged records because their tag
metadata cannot join the same atomic replacement condition. Process-local and
single-lock-domain backends can validate tag generations inside their atomic
domain, but portable protocols should not depend on tagged CAS behavior.

To refresh a live untagged value conditionally, pass the same expected and
replacement values to ``compareAndSet($key, $expected, $expected, $ttl)``.
The backend replaces the deadline only if its current value strictly matches
the expected value. Cached ``null`` is a value and an absent key returns
``false``.

``atomic()`` returns ``null`` rather than emulating missing backend primitives.
APCu and ScyllaDB expose this capability only with ``atomicMode: true``;
all consumers must use the same mode and ScyllaDB requires untagged entries.
Tiered caches expose it with a single atomic-capable pool or
``authoritativeOnly: true`` and an atomic-capable final pool. Node caches
expose it with ``apcuEnabled: false``. Ordinary multi-tier or APCu-backed
Node read-through mode remains non-atomic. These conditions concern atomic
operations, not the separate authentication-state lock capability.
See :doc:`adapters/apcu`, :doc:`adapters/scylladb`, :doc:`adapters/tiered`
and :doc:`node/index`.

For security-sensitive coordination, prefer ``failOpen: false`` when the caller
must distinguish a backend failure from an ordinary conditional miss. With
``failOpen: true``, atomic backend failures follow the normal CacheLayer runtime
policy: ``setIfAbsent()`` and ``compareAndSet()`` return ``false`` and
``getAndDelete()`` returns the provided default while ``backend_failure`` is
recorded.

Atomic exchange on Redis and Valkey
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

``Cache::atomicExchange()`` exposes the exchange capability on standalone
Redis and Valkey. It returns ``null`` for other pool configurations.

.. code-block:: php

   $exchange = $cache->atomicExchange();
   if ($exchange !== null) {
       $old = $exchange->getAndSet('state', 'next', ttl: 30, default: 'absent');
       $deleted = $exchange->compareAndDelete('state', 'next');
   }

Both methods work on untagged records. A strict value match is required to
delete, including for cached ``null``. An exchange with a positive or absent
TTL installs the replacement and returns the former live value. It returns
the supplied default for a missing or expired value or a non-positive TTL.
A non-positive TTL leaves storage untouched. Live tagged records are ineligible
for exchange. Strict signed caches also preserve rejected records.

The backend compares the observed record at the point of mutation. An
exchange makes at most four attempts and retries only confirmed concurrent
changes. An unknown native outcome follows the configured backend failure
policy.

Immutable options
-----------------

.. code-block:: php

   use Infocyph\CacheLayer\Cache\Cache;
   use Infocyph\CacheLayer\Cache\CacheOptions;

   function createCache(string $integrityKey): Cache
   {
       return Cache::redis('app', options: new CacheOptions(
           integrityKey: $integrityKey,
           maxPayloadBytes: 8_388_608,
           compressionThreshold: 4096,
           allowClosures: false,
           allowObjects: false,
           failOpen: true,
       ));
   }

Pass deploy-varying values from the application's composition root. CacheLayer
does not read process environment state. Options are isolated per instance and
cannot be changed after record processing begins.

Runtime failure policy
----------------------

Construction and configuration failures throw. With the default
``failOpen=true``, runtime read failures become misses and write/delete failures
return ``false`` while incrementing ``backend_failure``. Set ``failOpen=false``
to propagate the backend exception.

Adapters can be used directly as PSR-6 pools, but CacheLayer's tagging,
stampede protection, atomic capability discovery, metrics, and fail-open policy
live in the ``Cache`` facade. Prefer the facade unless the narrower adapter
behavior is intentional.

Operation metrics
-----------------

``Cache`` collects operation counts by default. Call
``$cache->setMetricsCollector(null)`` to disable counting for the facade and
its atomic operations, including an atomic facade obtained earlier. While
disabled, ``exportMetrics()`` returns an empty snapshot and still calls any
configured export hook. Pass a collector to resume counting. Node and tier
adapters manage their own metrics separately.

Set ``CacheOptions(detailedMetrics: true)`` for timings and additional counters.
For each backend call type, ``<name>_timed`` counts completed attempts, including
failures, and ``<name>_microseconds`` accumulates elapsed time. Examples include
``read_timed``, ``write_batch_microseconds``, and ``lock_acquire_timed``. Divide
the elapsed total by the sample count for the mean. Resolver metrics count only
actual resolver calls, including exceptions. ``remember_hit_after_lock_wait``
counts reads satisfied by the second cache check. Metric labels contain no keys
or values.

Tier snapshots count hits and misses per examined key and successful or refused
promotions per destination tier, for example ``tier_0_hits`` and
``tier_0_promoted_keys``. Array and WeakMap snapshots report retained entries.
``retained_encoded_bytes`` appears when an encoded-byte budget is configured and
measures stored payloads. Array caches also report cumulative capacity evictions.

For OpenTelemetry exporters, treat attempt counts and evictions as cumulative
counters and retained entries and bytes as gauges. Convert cumulative elapsed
microseconds to seconds. Keep these CacheLayer measurements under application
metric names. The OpenTelemetry ``db.client.operation.duration`` histogram
requires individual database operation samples from native driver instrumentation.
See the `OpenTelemetry database metrics conventions
<https://opentelemetry.io/docs/specs/semconv/db/database-metrics/#database-operation>`_.

Authentication-state capability
--------------------------------

Security-sensitive consumers can inspect only the effective policy they need:

.. code-block:: php

   $cache->isFailOpen();
   $cache->hasPayloadIntegrity();
   $cache->isAuthoritative();
   $cache->authenticationStateLock(); // ?LockProviderInterface

``isAuthoritative()`` is false for the null and tiered facades. A tiered cache
cannot safely provide a current monotonic authentication value because a stale
L1 read may hide newer lower-tier state. CacheLayer cannot detect whether an
injected Redis/Valkey/SQL/MongoDB client reads from a replica; applications must
provide a primary/authoritative connection when coordination depends on it.

``authenticationStateLock()`` returns a provider only when one was explicitly
configured by the facade factory, constructor, or ``setLockProvider()`` and the
cache is authoritative. Direct construction without a lock, ``nullStore()``,
and ``tiered()`` return null. This lets a consumer reject unsupported state
configuration instead of silently coordinating a distributed cache with a
process-local lock.

Tiering
-------

.. code-block:: php

   $cache = Cache::tiered([
       ['driver' => 'apcu', 'namespace' => 'app'],
       ['driver' => 'valkey', 'namespace' => 'app'],
   ]);

A batch is read once per tier for only the keys still missing, and lower-tier
hits are promoted upward in a batch. Writes and deletes are one batch per tier.
With ``authoritativeOnly: true``, the factory initializes only the final
pool. Reads and mutations use that pool exclusively.

Request-scoped read memoization
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Use a fresh memo for a request or job while sharing the configured backend.

.. code-block:: php

   $result = $cache->withRequestMemo(function (Cache $requestCache): array {
       return [
           $requestCache->get('settings'),
           $requestCache->get('settings'),
       ];
   });

Each callback receives a tiered facade with a bounded Array first tier, with
defaults of 128 entries and 1 MiB of encoded payloads. Writes go to the shared
backend and scoped mutations invalidate memoized values. Pass the scoped facade
to code that mutates cache state for the same request. Writes through other
facades may become visible after the scope ends. The memo is released when the
callback returns or throws. A retained facade then reads the shared backend
directly. The host controls the lifetime of the request and its asynchronous work.
