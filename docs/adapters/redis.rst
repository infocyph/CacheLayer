.. _adapters.redis:

=========================
Redis Adapter (``redis``)
=========================

Factory:

``Cache::redis(string $namespace = 'default', string $dsn = 'redis://127.0.0.1:6379', ?Redis $client = null)``

Requirements:

* ``ext-redis`` (phpredis)
* reachable Redis server

Highlights:

* distributed cache with namespace key prefixing
* ``MGET`` batch retrieval
* TTL via ``SETEX`` when expiration is set
* atomic coordination via ``Cache::atomic()``
* ``setIfAbsent()`` uses native ``SET NX`` with TTL in the same operation
* ``compareAndSet()`` compares the decoded logical value with PHP ``===`` and
  then uses Lua to replace only the exact raw blob that was observed
* distributed ``compareAndSet()`` rejects tagged records because tag-generation
  metadata is a separate key and cannot join the same atomic replacement guard
* ``getAndDelete()`` uses an atomic Lua consume operation
* factory auto-configures ``RedisLockProvider`` for ``remember()`` when using this adapter
* lock ownership uses random tokens with ``SET NX PX`` acquisition and atomic
  Lua renewal/release

Atomic coordination requires an authoritative Redis connection. Do not point
security-sensitive replay/state coordination at an asynchronously replicated
read endpoint. Use dedicated, untagged coordination keys.

Expiring bulk writes
--------------------

Set ``CacheOptions(redisPipelineChunkSize: 250)`` to send at most 250
expiring writes per pipeline on standalone Redis or Valkey. The default
``null`` keeps a single pipeline. Each chunk makes a separate round trip.
A failed chunk stops further writes. Earlier writes and successful writes
within the failed chunk can remain visible. The option bounds commands per
pipeline. Permanent writes still use ``MSET``, and values are encoded before
the first write.

Native script cache
-------------------

Set ``CacheOptions(redisScriptCache: true)`` for a native ``Redis`` client on
standalone Redis or Valkey. The adapter obtains script identifiers with
``SCRIPT LOAD`` and uses ``EVALSHA`` for execution. A confirmed ``NOSCRIPT``
response reloads and executes the script with ``EVAL``. Enable these commands
in the account's Redis ACL. An ambiguous
transport error or script failure retains the normal backend failure behavior.
See the `Redis EVALSHA command reference
<https://redis.io/docs/latest/commands/evalsha/>`_.

With this option enabled, a group of missing tag generations is initialized
in batches of at most 128 tags. The script returns a generation created by
another client before initialization. Existing generations are fetched with
``MGET``.

Strict reads report server errors encountered by ``GET``, including a key
with the wrong Redis type. Strict bulk reads check the whole batch in one
script on a raw client. An injected client with a serializer, compression
or key prefix uses individual ``GET`` calls so phpredis applies its options.

DSN notes:

* host/port parsed from DSN
* optional password and DB selection (``/db-index``) are supported

Example
-------

.. code-block:: php

   use Infocyph\CacheLayer\Cache\Cache;

   $cache = Cache::redis('api', 'redis://127.0.0.1:6379/0');

   $response = $cache->remember(
       'endpoint.v1.users.page.1',
       fn () => fetchApiPayload(),
       ttl: 30,
       tags: ['users'],
   );

   $atomic = $cache->atomic();
   $claimed = $atomic?->setIfAbsent('webhook.claim.42', true, 300);
   $advanced = $atomic?->compareAndSet('workflow.state.42', 'pending', 'running', 300);
