.. _memoize.functions:

=========================
Memoize Function Helpers
=========================

memoize(callable, params)
-------------------------

``memoize($callable, $params)`` caches return values by:

* callable identity, including the identity of each Closure instance
* normalized parameters hash

Closure capture graphs are not traversed for identity; this avoids recursive-capture exhaustion while distinct live Closure instances remain isolated.

Internally this uses ``Memoizer::get()``.

.. code-block:: php

   $sum = memoize(fn (int $a, int $b) => $a + $b, [2, 3]);

remember(object, callable, params)
----------------------------------

``remember($object, $callable, $params)`` caches values per object instance
(using ``WeakMap`` inside ``Memoizer``).

The bucket is removed when its owner is garbage-collected. A cached value
can keep the owner alive if its object graph refers back to the owner. Use a
request-owned memoizer or flush it at the job boundary when results retain
their owners.

.. code-block:: php

   $svc = new MyService();

   $value = remember($svc, fn () => expensiveLookup());

once(callback)
--------------

``once($callback)`` is call-site based memoization via ``OnceMemoizer``.

Key details:

* cache key includes the exact caller file/line/context + callback fingerprint
* bounded cache size of 2,048 entries with oldest-entry eviction

.. code-block:: php

   $columns = once(fn () => loadColumnNames());

Isolated capacity and overlapping calls
---------------------------------------

``Memoizer::isolated(maxEntries: 256, maxObjectBuckets: 64)`` creates an
independent memoizer with up to 256 entries per bucket and 64 object buckets.
The limit applies to entry counts. A new object computes without storing when
the object limit is reached. Buckets for existing objects continue to work.

Set ``maxRetainedBytes`` on an isolated memoizer to share one admission
budget across the static bucket and all live object buckets. Accounting
includes memoization keys, string bytes, fixed-size scalar charges, and
the keys and values in bounded arrays. The total measures accounted payload,
with PHP heap and cache bookkeeping outside that budget. Results remain
native PHP values.

A result that exceeds the remaining budget, contains an object, resource, or
PHP reference, or exceeds the traversal limit is returned without caching.
The budget cannot be combined with ``cacheFailures: true``. Expiry on
access, entry-count eviction, object collection, and ``flush()`` reclaim
the affected entries. This option applies to ``Memoizer``, including
``get()`` and ``getFor()``.

Overlapping calls can each compute a result. The first live result published
for the key stays cached. A concurrent caller still receives its own result.
By default, exceptions propagate and the next call retries the computation.
If the memoizer is flushed during a computation, that computation can finish
and return its value without repopulating the flushed cache.

Optional expiration and explicit identities
-------------------------------------------

``Memoizer::isolated(ttlSeconds: 30.0)`` expires entries 30 seconds after a
computation completes. The TTL uses monotonic time. Expired entries are
discarded when accessed or evicted, so flush a long-lived memoizer when its
work finishes to release untouched results.

Pass ``identity: 'report-summary'`` to ``get()`` or ``getFor()`` to reuse a
result across equivalent callables. Identities are 1–256 bytes and are scoped
to the memoizer, normalized arguments, and object owner for ``getFor()``.
Choose a different identity when the computation or tenant changes.

With ``ttlSeconds`` configured, ``cacheFailures: true`` also retains thrown
exceptions until expiry, eviction, or flush. Hits rethrow the same instance.
Runwire cancellation and PHP errors always propagate without being stored.

Inspecting/Resetting Memoizer State
-----------------------------------

.. code-block:: php

   $memo = memoize();
   $stats = $memo->stats(); // ['hits' => ..., 'misses' => ..., 'total' => ...]

   $memo->flush();
   flush_memoizers(); // also resets once() and is suitable at request boundaries

Without Runwire request ownership, memoized state is process-local. In PHP-FPM
it normally follows the process lifecycle, while event loops and persistent
workers can reuse it across requests. When an active Runwire request is shared,
the helpers use request-owned memoizers and ``flush_memoizers()`` flushes only
that request. In a persistent concurrent Runwire runtime with no shared request
scope, helper calls bypass global memoization rather than risk cross-request
leakage.
