.. _adapters.memcached:

=================================
Memcached Adapter (``memcached``)
=================================

Factory:

``Cache::memcached(string $namespace = 'default', array $servers = [['127.0.0.1', 11211, 0]], ?Memcached $client = null)``

Requirements:

* ``ext-memcached``
* reachable Memcached server(s)

Highlights:

* distributed in-memory cache
* ``getMulti`` based batch reads
* TTL-grouped ``setMulti`` batch writes
* namespace clear replaces an opaque namespace generation and never calls server-wide ``flush``
* factory auto-configures ``MemcachedLockProvider`` for ``remember()`` when using this adapter
* lock leases use ``add`` acquisition and CAS-guarded renewal/release so an
  expired owner's cleanup cannot delete a replacement owner's lock

You may pass your own preconfigured ``Memcached`` client.

Use ``CacheOptions(failOpen: false)`` to report backend read failures.
With an integrity key, strict reads and atomic operations preserve rejected
records and report a backend exception. Migrate or expire legacy unsigned
entries before requiring authenticated records.

Example
-------

.. code-block:: php

   use Infocyph\CacheLayer\Cache\Cache;

   $cache = Cache::memcached('session', [
       ['127.0.0.1', 11211, 100],
   ]);

   $state = $cache->remember(
       'user.42.state',
       fn () => loadSessionState(42),
       ttl: 120,
   );

Memcached lock release uses a short-lived marker rather than an unconditional
DELETE. A subsequent owner can reclaim that marker immediately with CAS; the
previous owner's token cannot release or renew the new lock. Native CAS tokens
are passed through without a lossy floating-point conversion.
