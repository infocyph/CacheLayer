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
* The PHP 8.6 stable-dependency lane uses MongoDB PHP Library 2.6.0. The
  affected native tests retain their narrow PHP 8.6 skip with older
  versions 2.4.2 and 2.5.1 because those versions call the deprecated
  ``is_integer()`` function.

Release qualification
=====================

The ``78cd19c`` candidate passed the independent PSR-6 and PSR-16 suites,
the native backend and Runwire 5.0 matrices on PHP 8.4–8.6, and the
isolated production consumer. Its Composer archive contains 123 runtime
PHP files, verified byte-for-byte against Git. All 41 PR review threads
were resolved at that revision.
`Release Verification <https://github.com/infocyph/CacheLayer/actions/runs/52768041980>`__,
`Security & Standards <https://github.com/infocyph/CacheLayer/actions/runs/52768042571>`__,
`CodeQL <https://github.com/infocyph/CacheLayer/actions/runs/52768031125>`__.

Native failover tests verified that a retained Redis Cluster client can
continue after a graceful or abrupt promotion with phpredis 6.3.0 and
6.4.0. An acknowledged resolver reservation survived promotion, and
tag rotation on the promoted primary prevented stale publication.
Redis replication determines durability for writes that a replica has
yet to acknowledge.

The final consolidation shares PSR bulk validation and native reply
handling. Compared with the previous native qualification batch
(``8489531``), it removed one runtime file and 184 bytes of PHP. The
runtime totals 668,854 bytes, compared with the 547,634-byte 4.2 baseline.
The difference includes capacity controls, fencing, and native
failure and authentication handling.

The Linux resource gate under ``tools/release/resource-gate.py``
compares separate production installs. It checks successful requests
against a 2% throughput regression limit and a 2.5% control-variation
limit. Array, APCu, file, PHP-file, SQLite PDO, and Valkey passed the
component profiles, with 6,742,646 validated requests across measured
samples. The preceding release probes cover standalone Redis, Memcached,
SQLite-only Node, and a downstream DBLayer workload.

The opt-in Redis and Valkey script cache sent 466 bytes of input per
successful compare-and-set, down from 688 bytes with the script body.
Three interleaved 12-second windows per lane validated 2,037,248
operations on Redis 8.12 and Valkey 9.2. Median throughput changed by
+1.92% and +0.03%, with control differences of −0.51% and −1.11%.

On PHP 8.5.4 with CLI OPcache and dedicated loopback Redis, the Runwire 5.0
HTTP workload reached 374,640 requests per minute with two workers and
eight clients, and 594,592 with four workers and 24 clients. Median
throughput increased by 0.77% and 1.48% versus ``8489531`` with matched
dependencies. Each worker used one Redis connection and at most 4 MiB
of allocated PHP heap. A two-minute soak validated 577,623 requests
with the same heap peak. Use these figures for the measured
configurations. Deployment capacity and latency budgets depend on the
network, workload, and backend topology.

SQL Server remains an exploratory PDO target. A SQL Server 2025
fixture rejected the generic automatic schema DDL. End-to-end native
qualification still requires ``PDO_SQLSRV`` and a SQL Server schema
implementation. See :doc:`adapters/pdo` for the supported matrix.
