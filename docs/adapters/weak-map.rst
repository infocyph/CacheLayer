.. _adapters.weak_map:

===============================
WeakMap Adapter (``weakMap``)
===============================

Factory: ``Cache::weakMap($namespace, $options, $maxEntries, $maxRetainedBytes, $maxTagGenerations)``

Hybrid in-process adapter:

* scalar/array values stored as encoded blobs
* object values stored via ``WeakReference``/``WeakMap``

Object entries remain available while strongly referenced elsewhere. When an
object is collected, its cache entry can disappear naturally.

Reads check the requested object's lifetime and expiration. The adapter also
sweeps up to 16 object references every eight reads or insertions of new
object keys. The sweep releases metadata for collected or expired objects.
Strongly referenced objects and encoded scalar entries remain subject to
their own lifetimes.

The optional ``maxEntries`` counts encoded entries and weak references.
``maxRetainedBytes`` counts encoded payload bytes, excluding map metadata and
the objects held by the caller. At capacity the cache refuses an insertion or
replacement that would exceed the limit. Admission can reclaim collected or
expired entries in bounded batches. Both limits default to ``null``.

Use ``maxTagGenerations`` to bound process-local tag metadata separately.
Existing tags remain readable and invalidatable at capacity. Operations that
need new tags fail without evicting an existing generation. Clearing the
cache releases the tag metadata.

Use this adapter for disposable object lifecycle-aware caching. CacheLayer
reports it as non-authoritative because a weak value can disappear when its
last strong reference is released. Atomic operations honor tag generations
and reject an overlapping change when a serialization callback suspends.

Example
-------

.. code-block:: php

   use Infocyph\CacheLayer\Cache\Cache;
   use Infocyph\CacheLayer\Cache\CacheOptions;

   $cache = Cache::weakMap('objects', new CacheOptions(allowObjects: true));
   $dto = (object) ['id' => 42, 'name' => 'Ada'];

   $cache->set('dto.42', $dto, 30);
   $sameObject = $cache->get('dto.42');
