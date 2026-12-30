============================
CacheLayer 4.3 release notes
============================

CacheLayer 4.3 adds opt-in cache policies, extends local resolver fencing,
and improves invalidation and worker safety. Existing PSR-6 and PSR-16 entry
points continue to use their ordinary cache policies by default.

Cache policies
==============

* :doc:`cache` describes ``rememberMultiple()`` and ``rememberFresh()``.
  The latter supports separate fresh and hard TTLs, negative TTLs,
  caller-selected stale fallback, and host-scheduled refresh.
* ``CacheOptions`` can bound facade batches, deferred entry counts, and queued
  encoded bytes independently.
  Standalone Redis and Valkey can limit expiring commands per pipeline and use
  the native script cache. See :doc:`adapters/redis` for the ACL requirements.
  :doc:`adapters/redis-cluster` documents same-slot script caching and promotion.
  Native Redis Cluster caches and counters require phpredis 6.3.0 or later.
  Strict Redis-compatible and Memcached reads report native read failures.
  Strict signed Memcached, APCu, System V, MongoDB, and ScyllaDB operations
  preserve records they reject.
* Process-local array storage can bound retained entries, encoded bytes,
  and tag generations. Bounded array caches support opt-in least-recently-used
  eviction and reclaim expired records during writes. Entry-bounded caches
  can opt into native scalar reads. Use a non-evicting store for atomic
  coordination.
* :doc:`adapters/weak-map` documents optional limits for WeakMap entries and
  encoded payload bytes and tag generations, with bounded cleanup under
  admission pressure.
* ``rememberFenced()`` protects publication in a shared non-evicting array
  adapter, SQLite-only Node, standalone Redis and Valkey, and Redis Cluster
  with same-bucket tags. Peers using the
  same storage authority can revoke a reservation by invalidating or
  replacing the key.
* :doc:`memoize/functions` documents isolated memoizer TTLs, explicit callable
  identities, opt-in retention of exceptions, and a shared accounted byte
  budget for native scalar and reference-free array results.
* ``Cache::withRequestMemo()`` confines read memoization to a request or job.
  Its callback owns a bounded first tier and shares the underlying store.
* :doc:`adapters/tiered` documents host-controlled upper-tier read bypass
  and recovery, plus optional per-key read promotion. Active peers with
  bounded Array upper tiers can coordinate recovery through one standalone
  Redis or Valkey namespace using ``sharedRecovery: true``.
* ``Cache::coordinationCapabilities()`` describes the effective atomic adapter
  and lock domain. Detailed latency, tier, resolver, and retention metrics are
  available through ``CacheOptions(detailedMetrics: true)``.
* ``Cache::atomicExchange()`` exposes native compare-and-delete and
  get-and-set for untagged values in standalone Redis and Valkey.
* :doc:`counters` documents single-key operations on native Redis Cluster,
  bounded updates, conditional resets, and opt-in sliding expiration.

Cluster and Node deployments
============================

* :doc:`cluster/index` documents lag-aware reads and the optional grouping of
  adjacent invalidation events. Publish-first and transactional outbox events
  can replay on the originating node.
* SQLite cursor updates preserve progress recorded by an overlapping consumer.
  Redis Stream read failures preserve the cursor and local cache.
* Fenced publication on a receiving node takes effect when that node applies the
  invalidation. Use SQLite-only Node mode when the reservation must share the
  durable local storage authority.
* :doc:`node/index` documents opt-in SQLite database page, WAL checkpoint,
  and retained journal budgets.

Upgrading from 4.2
==================

* Hosts that opt into the :doc:`runwire` integration should use Runwire 5.
  The host still supplies the execution context and owns the worker lifecycle.
* For a rolling integrity-key rotation, deploy readers that accept both keys
  before switching writers. See :doc:`security` for configuration order.
* Redis and Valkey DSNs now reject query options, fragments, and credentials
  without a password. Inject a configured client for TLS and socket options.
* Strict signed Array, file, PHP-file, PDO, Node SQLite, standalone Redis, and
  Valkey caches report rejected stored records as backend failures. Use a new
  namespace or clear unsigned records before enabling the strict signed profile.
* Native MongoDB cache collections require an acknowledged write concern.
* :doc:`adapters/shared-memory` restores the previous store if a growing write
  exceeds the segment's capacity. :doc:`adapters/pdo` bounds reads from native
  payload streams using the configured stored-byte limit.
* Existing entries keep their persisted format. The new freshness policies
  derive their deadlines from the stored expiration.
* PHP 8.6 native CQL qualification builds the pinned upstream Scylla driver
  from source. The built extension belongs in the host runtime, independent
  of the Composer package.
