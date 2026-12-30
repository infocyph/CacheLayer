===============
Atomic Counters
===============

Atomic counters are separate from the normal ``Cache`` facade. They are for
shared integer state where ``get()`` followed by ``set()`` would race across
PHP workers or application nodes: rate-limit windows, authentication lockout
attempts, quotas, and replay-attempt counts.

Use Redis, Redis Cluster, or Valkey as the shared backend. Node Cache, APCu, and SQLite are not
distributed atomic-counter stores. Counter records live in a dedicated
``cachelayer:counter:<namespace>:`` keyspace, so clearing ordinary cache data
never resets rate-limit, quota, or replay counters that happen to share the same
logical namespace.

.. code-block:: php

   use Infocyph\CacheLayer\Counter\AtomicCounters;

   $counters = AtomicCounters::redis('authentication');
   $attempt = $counters->increment('login.203.0.113.10', ttlSeconds: 900);

   if ($attempt->value > 5) {
       denyLogin();
   }

``increment()`` and ``decrement()`` execute as one Redis/Valkey operation.
When a positive TTL is supplied, it is assigned only when that key is first
created; later increments do not extend the fixed window. Redis and Valkey
initialize the value and its expiration in the same ``SET``. Counter-only
backend ACLs must allow ``SET`` for the counter keyspace. A TTL rejected by the
server during initialization leaves the key absent. Each operation returns
``AtomicCounterValue`` with the resulting ``value`` and an ``initialized`` flag.
The Lua operation returns the counter value in decimal string form to preserve
values above Lua's 2^53 precision boundary. Values outside PHP's integer range and
malformed stored values fail closed with ``AtomicCounterException``.

.. code-block:: php

   $first = $counters->increment('quota.42', 1, 3600);
   // $first->value === 1; $first->initialized === true

   $later = $counters->increment('quota.42', 3, 3600);
   // $later->value === 4; $later->initialized === false; TTL is unchanged.

Use ``get()`` for a read, ``delete()`` to remove a counter, and
``decrement()`` for an atomic decrement. Counter keys allow letters, digits,
``_``, ``.``, and ``-``. A provided TTL must be a positive integer.

Valkey uses the same Redis-compatible client contract:

.. code-block:: php

   $counters = AtomicCounters::valkey('rate-limits', 'valkey://127.0.0.1:6379');

With Redis Cluster and phpredis 6.3.0 or later, pass the host-configured ``RedisCluster`` connection to
``AtomicCounters::redisCluster($client, 'rate-limits')``. Each counter acts on
one key in its primary's hash slot. The host chooses topology, timeouts, and
authentication. A lost response leaves the outcome uncertain. Retrying an
increment can apply it twice.

Use a client that executes commands immediately. Counter operations reject
caller-owned transactions and pipelines before issuing a counter command.

``changeBounded($key, $by, $minimum, $maximum)`` applies a signed change only
when its result fits the inclusive range. It returns ``null`` on rejection
without creating or changing a counter. ``resetIfEquals($key, $expected)``
sets a matching counter to zero and preserves its TTL. The optional
``replacement`` and ``ttlSeconds`` parameters set a different value or
replace the expiration. Missing and nonmatching counters return ``false``.
Use Redis or Valkey with ``SET KEEPTTL`` support for conditional resets.

Use ``changeSliding($key, $by, $ttlSeconds)`` when each accepted change
should start a new window. It accepts a positive or negative change and
requires a positive TTL. Overflow or a rejected TTL leaves the current value
and expiration in place. ``increment()``, ``decrement()``, and
``changeBounded()`` continue to use fixed expiration.

Counters are not a general replacement for authoritative accounting. For
payment, entitlement, or security decisions requiring durable auditability,
keep the authoritative record in a transactional data store and use counters
only for the bounded coordination/window concern.
