.. _adapters.pdo:

=========================
PDO Adapter (``pdo``)
=========================

Factory:

``Cache::pdo(string $namespace = 'default', ?string $dsn = null, ?string $username = null, ?string $password = null, ?PDO $pdo = null, string $table = 'cachelayer_entries')``

Requirements:

* ``ext-pdo``
* the target PDO driver for your DSN (``pdo_mysql``, ``pdo_pgsql``, etc.)

Highlights:

* supported PDO schemas and atomic operations for SQLite, MySQL, MariaDB,
  and PostgreSQL
* defaults to SQLite when no DSN/PDO is provided
* exact namespace isolation through composite ``(namespace, kind, cache_key)`` rows
* binary payload columns with physically separated data and metadata kinds
* automatic table/index initialization
* driver-aware upsert strategy:
  - PostgreSQL/SQLite: native ``ON CONFLICT``
  - MySQL/MariaDB: native ``ON DUPLICATE KEY UPDATE``
  - fallback path for other PDO drivers
* batched ``multiFetch()`` via single ``IN (...)`` query
* MySQL/MariaDB locking uses bounded connection-scoped named locks
* PostgreSQL locking uses the two-key advisory-lock form
* SQLite and other PDO drivers without advisory locks use a fallback-backed
  ``FileLockProvider`` lock by default
* expired data rows are misses and can be removed in bounded batches with
  ``PdoCacheAdapter::pruneExpired($limit)``

SQL Server qualification is exploratory. Generic PDO use depends on
schema compatibility and the configured lock provider's scope.

Schema creation can be separated from runtime access. Run
``PdoCacheSchema::install($pdo, 'cachelayer_entries')`` during deployment,
then construct ``PdoCacheAdapter`` with ``initializeSchema: false`` when the
application connection does not have DDL privileges. The convenience factory
keeps automatic initialization enabled.

PDO advisory locks remain owned by their creating connection until explicit
release or connection loss. ``refresh()`` verifies local token ownership and
server-side lock ownership; it cannot extend a real server-side timed lease because PDO
advisory locks are connection-owned. Treat ``leaseSeconds`` as API
compatibility, not automatic expiry. The provider rejects re-entrant
acquisition of the same lock across providers sharing one database session.
Do not externally release and reacquire CacheLayer locks on that session:
server-side advisory locks have no independent fencing token. MySQL/MariaDB
schema installation explicitly creates InnoDB tables and rejects existing
non-InnoDB tables; migrate those tables before use. When schema installation
is disabled, the deployment must ensure the table uses InnoDB.

For deployments that require native PDO coordination, construct the lock
provider in strict mode and attach it to the cache. Strict mode supports only
MySQL/MariaDB and PostgreSQL and throws ``UnsupportedPdoLockDriver`` at
construction for other PDO drivers; it never falls back to file locking.

.. code-block:: php

   use Infocyph\CacheLayer\Cache\Lock\PdoLockProvider;

   $cache->setLockProvider(PdoLockProvider::strict($pdo));

The default ``new PdoLockProvider($pdo)`` remains fallback-enabled. It is a
fallback-backed PDO lock on unsupported drivers, not a distributed PDO lock.
``effectiveLockProvider()`` exposes the configured coordination provider: the
PDO provider itself for native drivers, otherwise the exact fallback instance.
Consumers can select their state-coordination strategy before performing an
operation. This is not permission to retry a failed native mutation using a
different lock or to use local file locks for shared multi-host state.

Examples:

.. code-block:: php

   // Default sqlite file under sys temp: /tmp/cachelayer/pdo/cache_<namespace>.sqlite
   $cacheDefault = Cache::pdo('app');

   // MySQL / MariaDB
   $cache = Cache::pdo(
       'app',
       'mysql:host=127.0.0.1;port=3306;dbname=app',
       'user',
       'pass',
   );

   // PostgreSQL
   $cachePg = Cache::pdo(
       'app',
       'pgsql:host=127.0.0.1;port=5432;dbname=app',
       'postgres',
       'postgres',
   );

Typical Usage
-------------

.. code-block:: php

   use Infocyph\CacheLayer\Cache\Cache;

   $cache = Cache::pdo('orders');

   $summary = $cache->remember(
       'orders.summary.today',
       fn () => loadOrderSummary(),
       ttl: 60,
       tags: ['orders'],
   );

   // Invalidate all related records after an order mutation.
   $cache->invalidateTag('orders');

PostgreSQL schema installation serializes concurrent initializers using a
transaction-scoped advisory lock. The lock follows PostgreSQL's case folding
and length limit for unquoted table names. When the caller owns the
transaction, the lock stays held until that transaction ends. PostgreSQL cache
payload writes bind binary values explicitly so embedded NUL bytes and
non-UTF-8 bytes are preserved by BYTEA storage.

When a PDO driver returns a stream, cache reads and atomic operations read at
most ``CacheOptions::maxPayloadBytes`` plus one byte to detect an oversized
value. Streamed tag generations have a fixed bound. These limits cover reads
from the stream. Drivers may already have buffered the result before PHP
receives it.

Atomic PDO operations (conditional insert, compare-and-set and consume) retry
only classified transaction-abort or contention errors: MySQL/MariaDB 40001
with native error 1213, HY000 with native error 1205, PostgreSQL 40001 and 40P01,
and SQLite BUSY (including recognized extended BUSY codes). A started
transaction must be rolled back before replay; unknown commit outcomes and
other errors are not retried. Attempts are limited to eight, with jitter and
a five-second retry scheduling budget. The budget does not interrupt an
in-flight database call; configure database lock/statement timeouts separately.
SQLite retains its native busy timeout and will not start another attempt once
the retry budget is exhausted. Retry is disabled when object or Closure
payloads are enabled to avoid repeated user serialization hooks.
Caller-owned transactions are rejected rather than rolled back or replayed.
PostgreSQL uses explicit signed integer arguments for two-key advisory locks.

Bulk cache writes and deletes may span multiple statement chunks. They are not
automatically replayed as a single transaction after partial success. The
caller owns retry policy for application transactions and transactional
outbox publishing.
