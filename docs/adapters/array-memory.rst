.. _adapters.array_memory:

============================
Array Adapter (``memory``)
============================

Factory: ``Cache::memory($namespace, $options, $maxEntries, $maxRetainedBytes, $maxTagGenerations, $nativeScalarReads)``

In-process array-backed adapter for fast ephemeral caching.

Characteristics:

* no external dependencies
* not shared across processes
* TTL support via encoded expiration timestamps
* atomic coordination via ``Cache::atomic()`` inside the single PHP process
* ``setIfAbsent()``, strict ``compareAndSet()``, and ``getAndDelete()`` execute
  against the same in-process store without public read-then-write emulation
* tag generations live in the same process-local atomic domain, although
  portable atomic protocols should still use dedicated untagged keys
* useful as a deterministic test implementation of the atomic cache contract
* suitable for tests and simple local memo/cache layers

The atomic capability is process-local only; it is not a distributed
coordination mechanism.

``Cache::memory('local', maxEntries: 128, nativeScalarReads: true)`` keeps
untagged strings, integers, booleans, and null in memory after ordinary
payload admission. Reads reuse those values and their expiration. The mode
requires an entry limit. Tagged and structured values and caches with an
integrity key or compression threshold use the encoded path. Use the encoded
path when setting a retained-byte limit.

Example:

.. code-block:: php

   $cache = Cache::memory('local');
   $cache->set('foo', 'bar', 10);

   $atomic = $cache->atomic();
   $claimed = $atomic?->setIfAbsent('claim', true, 10);
   $advanced = $atomic?->compareAndSet('foo', 'bar', 'baz', 10);
