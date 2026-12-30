.. _memoize.trait:

=====================
``MemoizeTrait``
=====================

``Infocyph\CacheLayer\Memoize\MemoizeTrait`` provides lightweight per-object
memoization for class internals.

API
---

* ``memoize(string $key, callable $producer): mixed``
* ``memoizeClear(?string $key = null): void``

Producers for the same key can overlap in Fibers. Each caller receives its
computed result, and the first successful publication stays cached.
Clearing a key revokes pending publication for that key. Clearing the entire
memo retires all pending publication. A failed producer leaves any other
active producer eligible to publish.

Example
-------

.. code-block:: php

   use Infocyph\CacheLayer\Memoize\MemoizeTrait;

   final class ReportService
   {
       use MemoizeTrait;

       public function expensiveCount(): int
       {
           return $this->memoize(__METHOD__, function (): int {
               return computeCount();
           });
       }

       public function clearMemoizedCount(): void
       {
           $this->memoizeClear(__METHOD__);
       }
   }
