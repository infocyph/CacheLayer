# CacheLayer 4.3 — master modernization, consistency and resource-efficiency plan

Status: **IN PROGRESS.** Target CacheLayer 4.3 with optional Runwire 5.0 integration. Reassess CacheLayer's release version if the audit identifies an incompatible public contract, storage format, adapter interface, default consistency or atomic guarantee.

Repository: infocyph/CacheLayer only. Branch: `feature/cachelayer-4.3` from `main` at `daee641ed25f974a74ac28bad8f2c0e3afbf8a88`. Latest published release observed in the baseline: 4.2 (2026-11-28). Follow `vendor/infocyph/phpforge/resources/engineering-principles.md` as installed in this checkout. Record the resolved PHPForge revision and applicable rules before implementation and recheck them at phase boundaries.

## 1. Objective and non-negotiable engineering constraints

Develop a feature-rich, resource-light, secure PHP cache infrastructure library. Compete with Symfony Cache, Illuminate Cache and native backends on useful functionality, sustained successful throughput, resource consumption, interoperability and explicit correctness. Fastest/most secure/most feature-rich are objectives, not established facts; prove scoped claims with reproducible measurements and native/adversarial evidence.

- Correctness, security, explicit contracts, integrity and operational stability first; maximize sustained successful RPM inside hard resource and capacity budgets. Performance first, then safe scalability. For equal useful throughput prefer lower CPU, allocations, memory, network I/O, filesystem I/O, connections, and complexity. Never weaken correctness to win a benchmark or shrink source.
- **Dependency freeze with one exception.** In P00-02, change `infocyph/runwire` from `^4.0.1` to `^5.0` in root `require-dev` and the isolated Runwire consumer, and update the root Runwire suggestion text. Runwire remains an optional host-provided integration for CacheLayer consumers. Preserve all other package and extension declarations in `require`, `require-dev` and `suggest` against the root Composer baseline blob `549c72888a6b18b40b16c7617e557a04d66df474`. Record resolved and platform dependency changes and check declared constraints in CI. Install comparison packages in isolated fixture manifests. Keep unrelated manifest housekeeping separately authorized.
- PHP >=8.4; qualification across PHP 8.4/8.5/8.6 and existing backend/extension matrix. Modern supported backend versions with actual capability/driver checks. No new backend driver merely for parity. Existing adapters and contracts remain supported unless an explicitly approved major-release change says otherwise. Unsupported guarantees must fail explicitly, not use racy emulation.
- **Source footprint.** Aim to finish below the verified baseline of 547,634 production PHP bytes by deleting unused internals and consolidating equivalent operations before expanding. Count tracked production bytes, files, types and methods regardless of location. Record batch and cumulative deltas, with a concrete justification for retained growth. File, type and method counts guide review under STRUCT-02/03. Measure archive size, installed size and loaded code separately. Keep public compatibility, security, lifecycle guarantees and measured throughput as acceptance criteria.
- Put each operation in its existing cohesive owner. Reuse native operations and shared code where guarantees match. Ordinary cache paths should incur work only for enabled features and existing contracts. Measure specialized eviction, fencing and index structures before adopting them.
- Preserve separation: ordinary disposable Cache (PSR-6/16), optional atomic coordination, Node Cache (APCu L1 + SQLite L2), Cluster Cache (durable invalidation only), AtomicCounters (distinct keyspace/contract), process/request-owned memoization. No merging incompatible consistency models into one generic abstraction. Explicit authority/scope/expiration/ownership and failure contracts.
- Preserve HMAC and storage identity binding, default closure/object restrictions, bounded decode, strict input validation and private filesystem ownership; distinguish integrity from confidentiality. Use xxh128/xxh3 for non-security fingerprints only where identity/collision semantics permit; SHA3-256 for cryptographic digest use where appropriate. Retain existing HMAC-SHA256 and authenticated formats until a separately justified compatible migration; keyed integrity requires proper MAC and constant-time verification. No weakened crypto or key/token randomness for speed.
- No Redis-compatible server, consensus, distributed value replication, queue, HTTP caching framework, authentication/session/rate-limit business rules, independent background workers, automatic primary promotion, serialization framework, gratuitous adapters or aliases. Runwire/host owns execution; CacheLayer does not start workers. No false async for synchronous backend calls. No failover to independent stores for locks, claims, authentication state or counters.
- Work in CacheLayer only. DBLayer 7.0, Foundation, Webrick, ArrayKit, Runwire and other consumers may be read-only contract or representative workload references; no external repository changes or Composer bumps. Preserve DBLayer's existing ^4.2 range for 4.3. Document external blockers instead of changing other projects.
- GitHub Actions only for qualification/execution; Ubuntu-latest where supported, concurrency cancellation, no duplicate triggers for the same workload. Retain QA, analysis, security, PSR tests, documentation and native verification. Nonessential smokes/performance may be deferred explicitly in early non-hot-path batches, not omitted from release qualification; hot-path architecture changes require representative measurement. Do not suppress, weaken or fabricate checks, or extend skip rules to mask failures.
- Rolling batches: one coherent batch = one commit including tracker updates. Review cohesive boundaries; broad sweeps can cover 50+ files where sensible, not artificially padded. Resolve failures at root cause, proceed with independent work when feasible, no repeated completed batches. Exact-head evidence; no auto-merge or release without approval.

## 2. Pinned baseline and competitive context

| Measure | Baseline |
| --- | --- |
| Main commit | daee641ed25f974a74ac28bad8f2c0e3afbf8a88 |
| Latest observed release | 4.2 |
| Production PHP source | 547,634 bytes; 118 files |
| Total tracked file contents | 1,278,237 bytes |
| Cache core/adapters/locks/tiering | 376,336 bytes |
| Cluster | 70,104 bytes |
| Node | 48,784 bytes |
| Integration | 13,292 bytes |
| Support | 12,868 bytes |
| Memoization | 12,011 bytes |
| Counters | 7,910 bytes |
| Serializer | 3,605 bytes |
| Exceptions/functions | 2,724 bytes |
| Composer blob | 549c72888a6b18b40b16c7617e557a04d66df474 |

Prior comparative source snapshots: Symfony Cache 8.1 at 266d74db0fd9e41b4ffbb5f7fd5d22bbfe9abbb6 (567,092 bytes, 84 PHP files), Illuminate Cache 13.x at ad164560e001e715f87c60a0c64962b1131e203a (251,630 bytes, 66 files), Laminas Cache core at 319891c09960521dcb534173f595fdb68d6c7660 (187,928 bytes, 75 files). These exclude test/benchmark directories and external dependencies, not equivalent installed footprints or performance. Symfony provides useful early-expiration, marshalling and Redis tag-aware/chain references; Illuminate provides stale-while-revalidate, cache memoization and failover references. Laminas splits adapter packages. Use [Symfony Cache](https://github.com/symfony/cache), [Illuminate Cache](https://github.com/illuminate/cache), [Laminas Cache](https://github.com/laminas/laminas-cache), native PHP/APCu/phpredis/PDO and backend-native operations as references only. No copying third-party source without license review.

### Inherited functionality and native qualification

Existing 16 public factory choices (including tiering and SQLite), PSR-6/16, native bulk, generation-tagged records, bounded lock wait and TTL jitter, optional atomic set-if-absent/CAS/consume, native lock providers, integer Redis/Valkey counters, APCu+SQLite Node, durable Cluster invalidation, transactional outbox, per-node cursor/replay/gap recovery, identity-bound signed/compressed payloads, memoization, metrics and optional Runwire integration are not missing. Keep existing semantics and tests.

4.2 release documentation records PR #37 hosted PHP 8.4/8.5/8.6 QA/analyzer, benchmarks, PSR, docs and release verification, including native Redis Cluster and ScyllaDB CQL/LWT smoke tests. Native ScyllaDB driver coverage is 8.4/8.5; PHP 8.6 native binary unavailable at release. Composer also contains a narrow temporary PHP 8.6 real-MongoDB skip for vendor is_integer() deprecation. Recheck actual upstream availability and remove that skip only when native tests pass without it; no invented support and no expanding exclusions. Track exact backend versions/extension builds and any unavailable matrix as explicit blocker/limitation. Do not equate passing microbenchmarks with comparative sustained throughput superiority. Historical PostgreSQL lock incident not independently reproduced, regression tests passed; preserve evidence and test affected contracts.

### Concrete findings to investigate first (not universal vulnerability claims)

- MEM01–03/08: ArrayCacheAdapter stores encoded records and tag metadata in arrays, removes stale records when accessed, no total capacity seen. Unique keys and never-read expired records can retain memory in a long-lived instance. Add explicit bounded disposable-storage modes; do not evict authoritative live coordination state silently. WeakMap scalar storage and metadata and deferred buffers require independent bounds.
- ATM01–05 / CLU03: Cache::remember captures tag generations, refreshes lease and checks generations before publication, but refresh/check/write are separate operations; unlocked fallback can compute concurrently. Existing tagged snapshots prevent stale-tag hits when correctly verified, but plain key invalidation cannot fence a resolver already reading old source data (documented). Require capability-qualified atomic publication evidence; no claim that ordinary deletion, remote lag or lock renewal alone implies linearizability.
- OBS01: Cache constructor defaults to InMemoryCacheMetricsCollector; metric calls occur on ordinary operations. Measure disabled/opt-in path, preserve existing default contract for 4.3.
- MEM05/OPT02–04: ArrayCacheAdapter encodes values even in process memory. Evaluate native-value path only if expiry, copy/reference semantics, identity binding and configured object/closure/integrity policy are preserved. Do not bypass codec security as optimization.
- ADP04: RedisCacheAdapter clear scans namespace; Memcached and Redis Cluster have namespace generations. Evaluate native generation design against scan, round trips, namespace fences, orphaned persistent records and cleanup cost. No unbounded orphan retention.
- TIR01–03/07: TieredCacheAdapter l1Readable fence is instance-local. Audit cross-instance partial failures, concurrent promotions and generation/authority recovery. Existing ordinary tier reads are not a portable distributed atomic contract; keep explicit authoritative-only and SQLite-only conditions.
- MZ01/02/06: Memoizer caps each bucket at 2,048 entries FIFO; aggregate bytes and many live object buckets remain separate concerns. WeakMap value may retain a key or graph. Audit scope and memory lifecycle, don't imply global bound from per-bucket count.
- POL01–10: present remember/jitter/locks/failure policy is not an explicit fresh/stale/hard-expired state machine. Add optional, bounded freshness and refresh scheduling without implicit background processing.

Source references: src/Cache/Cache.php, CacheOptions.php, Adapter/ArrayCacheAdapter.php, Adapter/AbstractCacheAdapter.php, Adapter/TieredCacheAdapter.php, Adapter/RedisCacheAdapter.php, Adapter/CachePayloadCodec.php, src/Memoize/Memoizer.php, docs/cluster/_content.inc, docs/node/_content.inc, docs/security.rst, docs/release-4.2.rst, docs/counters.rst.

## 3. Phase tracker

P00–P16 are phase IDs, separate from item priority P0/P1/P2. P0 confirmed security/correctness defects block affected work immediately regardless of phase. Baseline and architectural consolidation precede substantial expansion. Optimization and security review continue throughout. Reuse implementation owners for overlapping fencing, metrics, bounds and errors.

| Phase | Scope and exit contract | State |
| --- | --- | --- |
| P00 | Baseline and resource measurements, dependency delta, Runwire 5.0 migration, public contracts, native matrix, version decision and reproducible budgets | Local baseline and migration verified. Hosted matrix and sustained budgets pending. |
| P01 | Full PHPForge audit of all production files and relevant tests/config/docs; classify actual findings and map inventory | Initial analyzer findings resolved. Full audit pending. |
| P02 | Remove unused internals and consolidate equivalent code before feature expansion. Verify public compatibility and record production footprint deltas | Cache reads, bulk results, resolver flow, Memcached expiration and facade formatting consolidated. Remaining source areas pending. |
| P03 | CPU, memory, serialization and network optimization (OPT01–25); A/A and A/B equivalence | Pending |
| P04 | Native atomic coordination, conditional publication, invalidation fences and outcome classification (ATM) | Fenced publication is implemented for a shared array adapter instance and SQLite-only Node peers. Non-SQLite distributed stores remain open. |
| P05 | Explicit freshness, refresh, jitter, miss and scheduling policies (POL) | All ten policies implemented and documented. Release-wide qualification remains tracked in P14–P16. |
| P06 | Bounded local memory, deferred buffers, metadata, storage maintenance and eviction (MEM) | Deferred buffers and array-cache capacity implemented. WeakMap and other storage capacity controls remain open. |
| P07 | Tier consistency, disposable failover, request-local read memoization (TIR) | Same-instance promotions are fenced, authoritative-only peer behavior is verified, and upper TTL and promotion policies are configurable. Cross-instance coherence for ordinary caching, failover and request-local memoization remain open. |
| P08 | Runtime native adapter qualification, limits and optimized bulk/script/clear paths (ADP) | Facade batch limits and Redis/Valkey expiring pipeline limits implemented. Other native bound and topology audits remain open. |
| P09 | Cluster and Node coherence, lag, outbox/replay/recovery and bounded maintenance (CLU) | SQLite-only local resolver fencing, replay ordering, optional lag bypass, bounded coalescing, and Redis retention recovery verified. APCu coherence and sustained PDO recovery remain open. |
| P10 | Atomic counters and locks, scope, renewal and exact integer semantics (CNT) | Native primary-slot counters, exact bounds, conditional reset, optional sliding expiry and lock deadlines implemented. Dynamic lock scope and further backend renewal qualification remain open. |
| P11 | Payload security, integrity, serialization and backend trust boundaries (SEC) | Integrity rotation, bounded compression, file containment and Redis-compatible DSN validation verified. Native allocation and remaining backend trust audits stay open. |
| P12 | Memoization ownership and retention, plus persistent-worker lifecycle qualification on the P00-02 Runwire baseline (MZ) | Configurable isolated limits, TTL and failure policy, and flush-safe Fiber interleavings implemented. Byte budgets and sustained worker qualification remain open. |
| P13 | Optional low-overhead observability and diagnostics (OBS) | Facade metric collection can be disabled. Remaining diagnostics are open. |
| P14 | Full codebase re-audit, adversarial tests, native backend/PSR qualification and compatibility | Pending |
| P15 | Comparative benchmarks, sustained resource and persistent-worker qualification | Matched two-worker memory, standalone Redis and Node SQLite workload verified at `bd7c339`. External comparators, broader workloads and final-candidate resource qualification remain open. |
| P16 | Docs/upgrade/examples, exact-head gates, reconciliation and release readiness; human merge/tag approval | Clean documentation, a verified archive and an isolated no-dev consumer passed at `aa37080`. Final candidate qualification remains open. |

## 4. PHPForge and resource optimization tracker

Apply all 13 applicable PHPForge families CORE/FLOW/PERF/COMPAT/TYPE/STRUCT/REQUEST/MEM/SEC/DATA/OBS/CONFIG/OPS and EXEC-01–03. Record exact rule ID, boundary, ruling, evidence and status. Justify rules marked inapplicable. Use installed PHPForge tools and existing detectors first. Prioritize PERF-01–07, TYPE-01, STRUCT-02–05/07–11/13, REQUEST-02, MEM-01/07/09, DATA-03/04/06/07, CONFIG-01/02 and OPS. Use structural thresholds as review triggers and keep existing detectors and security boundaries in force.

| ID | Optimization audit target | State |
| --- | --- | --- |
| OPT01 | Reduce cache-item allocations | Pending |
| OPT02 | Eliminate redundant record serialization | Pending |
| OPT03 | Reduce repeated payload decoding | Closure hydration decodes Base64 once. Other adapter decode paths remain open. |
| OPT04 | Optimize local native-value operations | Pending |
| OPT05 | Consolidate redundant key validation | PSR bulk facade methods now share one key-format validation pass. Other adapter paths remain open. |
| OPT06 | Consolidate TTL calculation | Memcached values and locks share expiration normalization. Other adapter TTL paths remain open. |
| OPT07 | Minimize DateTime object creation | Pending |
| OPT08 | Reduce unnecessary closure allocations | Pending |
| OPT09 | Optimize non-cryptographic fingerprinting | Pending |
| OPT10 | Preserve efficient cryptographic integrity verification | Pending |
| OPT11 | Minimize intermediate bulk-operation arrays | PSR-16 bulk reads reuse keyed PSR-6 results. Other bulk paths remain open. |
| OPT12 | Reduce tag-generation network round trips | Pending |
| OPT13 | Optimize Redis pipeline construction | Expiring Redis and Valkey writes can bound pipeline length. The default remains a single pipeline. |
| OPT14 | Optimize Redis Cluster bucket grouping | Pending |
| OPT15 | Reduce unnecessary SQLite/PDO queries | Pending |
| OPT16 | Optimize WeakMap pruning | Incremental reference cleanup verified and measured under MEM07. |
| OPT17 | Reduce filesystem metadata calls | Pending |
| OPT18 | Optimize compression crossover thresholds | Writes compare the complete plain and compressed record sizes. Backend-specific CPU and network crossover measurements remain open. |
| OPT19 | Bound deferred-write retention | Pending |
| OPT20 | Bound process-local metadata | Pending |
| OPT21 | Minimize metrics and logging overhead | Facade collector bypass measured under OBS01. Adapter diagnostics remain open. |
| OPT22 | Avoid unnecessary backend initialization | Pending |
| OPT23 | Consolidate adapter-level shared algorithms | Memcached bulk writes, atomic writes and locks share native expiry conversion. Other adapter algorithms remain open. |
| OPT24 | Profile persistent-worker memory retention | Pending |
| OPT25 | Establish workload-specific resource regression gates | Pending |

Prioritize core Cache/adapters/atomic/codec/lock paths (largest subsystem), then Node/Cluster and memoization ownership. Measure native batch command counts, bytes transferred, tag round trips, encode/decode/compression cost and capacity before PHP syntax micro-optimization. Keep simple paths direct, consolidate only genuinely equivalent code, retain native-specific behavior. Do not make ordinary get/set pay for advanced features that are unused. Audit all 118 baseline production files; maintain a disjoint reviewed-path register.

### Consolidation review (P01/P02)

- Check references from production, tests, Composer autoloading, docs, examples and known consumers before removing a class, method or file. Record its caller, responsibility and replacement if applicable. Preserve published symbols, named arguments, subclass hooks and on-disk contracts in 4.3.
- Start with duplicate key/TTL normalization, single and bulk tag snapshot validation, adapter record hydration and deferred-state cleanup, and repeated request memoizer setup in the existing Runwire bridge. These are review candidates. Verify the same validation order, copy and expiry semantics, batch round trips and failure behavior before sharing code.
- Delete dead internals and inline trivial private forwarding where the caller stays clear. Share repeated behavior through an existing owner or a private method. Under STRUCT-04/08, justify each new production type or file and merge types only when lifecycle, dependencies and reason to change align. Preserve independently owned resources, PSR contracts and native atomic scopes.
- For each change, record removed and added files, types and methods, the byte delta, preserved callers and verification. Run affected public entry points and measure loaded files, allocations, backend operations and successful throughput where the change touches hot paths. Apply the same review to each later feature so new code earns its footprint.

## 5. Complete feature and audit inventory

All 106 earlier feature/audit candidates and 25 optimization targets are preserved. These are NOT 106 proven missing features; verify current exact source/contract before implementation. P0 = safety/correctness; P1 = useful core feature; P2 = selective advanced candidate requiring value/complexity evidence; Audit = determine priority after verification. Every ID must receive a final disposition: implemented, already covered with evidence, consolidated into canonical ID, satisfied by documented native/existing path, or explicitly approved exclusion with rationale. No silent deletion or duplicate subsystem.

### Freshness and cache policies (P05)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| POL01 | P1 | Stale-while-revalidate | `rememberFresh()` can return a still-live value once the host accepts refresh work. The queued refresh rechecks the current value and lock. |
| POL02 | P1 | Stale-if-error | The caller selects eligible resolver failures. The facade rechecks liveness and tag generations before using a fallback. Runwire cancellation propagates. |
| POL03 | P1 | Probabilistic early expiration | `earlyRefreshSeconds` bounds the opt-in window for sampling ahead of the fresh deadline. The post-lock check skips a newer fresh value. |
| POL04 | P1 | Explicit soft and hard TTL | `FreshnessPolicy` separates the refresh threshold from the exact stored expiration using the existing record format. |
| POL05 | P1 | Configurable TTL jitter | Implemented in `CacheOptions`. Tested disabled jitter, bounds and legacy large TTL handling. |
| POL06 | P1 | Configurable resolver lock-wait and lease budgets | Implemented in `CacheOptions`. Tested acquisition and renewal with default and explicit timings. |
| POL07 | P1 | Explicit refresh scheduling callback | The host accepts a key and refresh closure or declines for inline resolution. Scheduling and queue limits stay host-owned. |
| POL08 | P1 | Negative-caching policy | `negativeTtl` assigns a separate lifetime to `null` results. Zero skips storing `null`. Cached negative results stay fresh until expiry. |
| POL09 | P1 | Batch remember with miss-only resolution | `rememberMultiple()` reads up to 1,000 keys in one initial batch and reuses per-key lock and publication rules for misses. |
| POL10 | P2 | Adaptive refresh based on computation cost | Adaptive mode uses a smoothed monotonic resolver duration to adjust early refresh probability. The policy instance retains one bounded estimate. |

### Atomic coordination and consistency (P04)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| ATM01 | P0 | Conditional resolver publication | `rememberFenced()` requires a live reservation in Array and SQLite-only Node stores. Other stores remain open. |
| ATM02 | P0 | Key-level invalidation fencing | Deletes and newer writes revoke the stored reservation in Array and across SQLite Node connections. Other stores remain open. |
| ATM03 | P0 | Namespace-clear versus in-flight write fencing | Clearing Array or a SQLite Node namespace revokes reservations. Other stores remain open. |
| ATM04 | P0 | Lock ownership validation during publication | Array and SQLite Node check ownership and lease after encoding. SQLite checks the captured tag generations in the conditional publication transaction. |
| ATM05 | P1 | Backend-qualified fencing tokens | Fencing covers one non-evicting Array instance or SQLite-only Node peers sharing a database and namespace. |
| ATM06 | P1 | Native compare-and-delete | Pending |
| ATM07 | P1 | Native get-and-set | Pending |
| ATM08 | P1 | Native conditional TTL refresh | Pending |
| ATM09 | P0 | Explicit atomic capability and scope descriptors | Pending |
| ATM10 | P0 | Unknown-outcome and conditional-miss classification | Redis Stream inspection distinguishes failures from empty history. Redis Cluster separates a failed read batch from absence. Other adapter outcome classification remains open. |
| ATM11 | P1 | Bounded contention and cancellation contracts | Lock retry timing implemented in CNT09. Host cancellation and synchronous I/O limits remain open. |
| ATM12 | P0 | Tagged atomic mutation semantics audit | Array compare-and-set rechecks the observed record, expiry and tags after encoding. WeakMap atomics honor tag generations and reject overlapping mutations during codec callbacks. Other adapters remain open. |

### Local memory and storage efficiency (P06)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| MEM01 | P0 | Configurable local-cache entry limits | Array cache implemented. WeakMap review pending. |
| MEM02 | P0 | Configurable retained-byte budgets | Array cache counts persisted encoded bytes. Deferred, WeakMap and memoizer byte budgets remain open. |
| MEM03 | P0 | Bounded expired-entry cleanup | WeakMap object metadata is cleaned incrementally. Other local storage expiry sweeps remain open. |
| MEM04 | P1 | Explicit FIFO/LRU eviction strategies | Write-order FIFO for bounded array caches. LRU remains open. |
| MEM05 | P1 | Native-value process-local fast path | Pending |
| MEM06 | P0 | Bounded deferred-write buffers | Entry count bounded when configured. Verified replacement at capacity and retry after failure. Retained bytes remain open under MEM02. |
| MEM07 | P1 | Weak-reference pruning optimization | The WeakMap adapter periodically checks at most 16 references and validates the requested key directly. |
| MEM08 | P0 | Tag metadata retention audit | Array tag capacity refuses additional metadata while preserving existing generations. Other adapters remain open. |
| MEM09 | P1 | File cache disk-capacity controls | Pending |
| MEM10 | P1 | Node SQLite size and maintenance budgets | Pending |

### Tiering, failover and request-local cache (P07)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| TIR01 | P0 | Cross-instance tier consistency audit | Tests with independent upper pools verify authoritative-only reads observe completed writes, deletions, and clears from a peer. Ordinary mode remains disposable. |
| TIR02 | P0 | Failed promotion and partial-write recovery | A late or failed local promotion keeps the upper tiers bypassed until a successful clear. Cross-instance recovery remains open. |
| TIR03 | P0 | Stale promotion versus invalidation race protection | Single and bulk lower-tier reads skip promotion after an intervening local mutation. Overlapping saves cannot reopen upper tiers. Cross-instance fencing remains open. |
| TIR04 | P1 | Configurable per-tier TTL | Optional upper-tier caps apply to writes and promotions and preserve a shorter existing expiration. |
| TIR05 | P1 | Configurable promotion and admission policies | `promoteOnRead` selects upward promotion or serving lower hits directly. Per-key admission remains open. |
| TIR06 | P1 | Explicit disposable-cache failover | Pending |
| TIR07 | P0 | Authority reconciliation after backend recovery | Pending |
| TIR08 | P1 | Request-scoped read memoization decorator | Pending |
| TIR09 | P0 | Mutation-aware local memo invalidation | Pending |
| TIR10 | P0 | Request ownership and tenant isolation audit | Pending |

### Native backend adapter completeness (P08)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| ADP01 | P1 | Runtime-qualified backend capability discovery | Pending |
| ADP02 | P0 | Native batch-size and payload limits | Optional facade admission caps key batches before native I/O, including iterable inputs. Backend-specific byte and command limits remain under audit. |
| ADP03 | P1 | Configurable Redis pipeline chunking | Standalone Redis and Valkey support an opt-in limit for expiring bulk pipelines. A failed chunk stops later writes. |
| ADP04 | P1 | Generation-based Redis namespace clearing evaluation | Pending |
| ADP05 | P1 | Redis script caching using native facilities | Pending |
| ADP06 | P0 | Redis Cluster topology and redirection audit | Verified `ASK` and `MOVED` during native slot migration. Split-slot batch rejection becomes a strict backend failure, preserving ordinary fail-open defaults. Replica promotion remains outside this exercise. |
| ADP07 | P0 | Memcached expiration/CAS consistency audit | Pending |
| ADP08 | P0 | PDO transaction and schema initialization audit | Pending |
| ADP09 | P2 | PDO SQL Server native atomic qualification | Pending |
| ADP10 | P0 | MongoDB acknowledgement and expiry audit | Pending |
| ADP11 | P0 | ScyllaDB LWT consistency and native-driver qualification | Local PHP 8.6 CQL and LWT smoke passed against v1.5.1 built from source. The new hosted lane validates the same driver source. |
| ADP12 | P0 | APCu/shared-memory ownership and capacity audit | Verified native deletion of absent and duplicate keys, including grouped consumer progress through APCu. Shared-memory and capacity audits remain open. |

### Cluster and Node Cache (P09)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| CLU01 | P1 | Configurable maximum acceptable invalidation lag | `maxInvalidationLagSeconds` limits the oldest pending event age on the guarded read path. |
| CLU02 | P1 | Health-aware local cache bypass | `cacheForRead()` bypasses the local facade while lag, missing history, or consumer failure makes the view unsuitable. Disabled by default. |
| CLU03 | P0 | In-flight resolver fencing during invalidation | Consumed invalidations revoke an in-flight `rememberFenced()` reservation on a SQLite-only receiving node. Delivery before application remains eventual. APCu remains outside this guarantee. |
| CLU04 | P0 | Durable event deduplication audit | Consumers reject duplicate and out-of-order IDs. Cursor updates expect prior progress, and a failed local mutation can replay at least once. Outbox and publish-first events safely reapply to the origin. |
| CLU05 | P1 | Namespace/key/tag event coalescing | Optional coalescing applies contiguous runs sharing a namespace and event type, with a 200-identifier bound. Failed groups retain the previous cursor boundary. |
| CLU06 | P1 | Bounded consumer backpressure | Existing drain caps both batch size and batch count. Verified a three-event backlog leaves the third event after two one-event batches. |
| CLU07 | P1 | Consumer lag and backlog metrics | Status reports the oldest pending retained event's age. PDO reports a pending count. Redis Stream count is unavailable. |
| CLU08 | P0 | Cursor ownership and concurrent-consumer audit | The bundled SQLite cursor rejects a stale position update across independent connections. Duplicate local invalidations follow the at-least-once contract. Custom cursor ownership remains host-defined. |
| CLU09 | P0 | Outbox transaction ordering and failure audit | Verified rollback, commit, origin replay, full-length origins, marker collisions, and SQL serialization through transaction completion. Publish-first failure now replays from durable history. |
| CLU10 | P0 | Retention-gap and recovery stress testing | Native Redis matched replay samples tested 12,000 events and 12 complete history losses per sample. PDO gap regressions pass. Sustained PDO recovery remains open. |
| CLU11 | P0 | Node generation and APCu/SQLite coherence audit | Same-instance mutations fence SQLite read-through promotion and clear L1 after a late copy. Verified SQLite-only authority across independent connections. Independent APCu segments remain eventually coherent. |
| CLU12 | P1 | Bounded WAL, pruning and checkpoint lifecycle | Existing host-driven maintenance bounds each expired-row prune and uses passive checkpoints. File/WAL capacity and pressure qualification remain open under MEM10. |

### Atomic counters and locking (P10)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| CNT01 | P1 | Native Redis Cluster counter support | Implemented with one key per primary hash slot. Native three-primary fixture verifies separate clients and keys across slots. |
| CNT02 | Audit | Atomic initialize-or-increment contracts | Redis and Valkey initialize with one value-and-expiry write. Verified one initializer under separate-process contention and positive TTL rejection without a partial mutation. |
| CNT03 | P1 | Atomic bounded increment/decrement | `changeBounded()` checks the pre-image range in one native script before applying a signed change. No mutation on rejection. |
| CNT04 | P1 | Compare-and-reset counter operations | `resetIfEquals()` compares decimal integers exactly, retains the existing TTL by default, and supports a replacement expiration. |
| CNT05 | P1 | Explicit fixed versus sliding expiration policy | Existing increments and bounded changes keep the fixed window. `changeSliding()` applies a signed change and renews expiry atomically. |
| CNT06 | P0 | Counter overflow and malformed-state qualification | Native Redis, Valkey, and Redis Cluster verify fixed TTLs, integer boundaries, and failure handling. Native wrong-type read replies now raise `AtomicCounterException`. |
| CNT07 | P0 | Lock scope and authority descriptors | Documented file, PDO fallback and advisory, Memcached CAS, and Redis lease domains. The runtime descriptor remains open. |
| CNT08 | P0 | Native lock renewal and loss handling | Redis and Valkey regressions verify an expired owner cannot renew or release its replacement. Other native lease-loss cases remain open. |
| CNT09 | P1 | Bounded lock acquisition with deadlines | Built-in polling providers share a monotonic deadline and limit each retry sleep to the remaining wait. Synchronous calls in progress still depend on backend timeouts. |
| CNT10 | P1 | Atomic counter network-round-trip optimization | Fixed, bounded and sliding changes and conditional reset use one native request. Script caching and comparative throughput remain open. |

### Payload security and serialization (P11)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| SEC01 | P1 | Integrity-key rotation | Writes use the active key. Reads accept up to four configured previous keys with the existing record format and identity binding. |
| SEC02 | P1 | Explicit payload format/version lifecycle | Reads accept the existing v2 formats and identity-bound signature envelope. Unknown versions miss. Deployment and retirement behavior is documented. |
| SEC03 | P0 | Backend-specific payload size enforcement | Pending |
| SEC04 | P0 | Bounded encode/decode work and memory | Stored, serialized and expanded byte limits and array-graph depth/node checks verified. Native allocation and backend limits remain open. |
| SEC05 | P0 | Compressed payload amplification audit | Verified finite-limit decode bounds before deserialization and plain fallback when the Base64 representation expands a write. |
| SEC06 | P0 | Closure and nested-object serialization audit | Verified top-level closure opt-in and default object policy. Application callbacks and captured object graphs remain a deployment trust boundary. |
| SEC07 | P2 | Optional authenticated encryption evaluation | Pending |
| SEC08 | P0 | Executable PHP cache trust-boundary audit | Documented execution before record validation. PHP-file reads now reject symlinked entry and metadata files. Private deployment-owned roots remain mandatory. |
| SEC09 | P0 | Filesystem containment and race-condition audit | File and PHP-file entry and tag reads reject symlinks. Verified default fallback, strict failure, and subsequent normal reads. Runtime ancestor replacement remains outside this audit's verified scope. |
| SEC10 | P0 | TLS, credential and connection-policy audit | Redis-compatible DSNs reject unsupported schemes and transport options, fragments, and incomplete credentials before connecting. TLS certificate settings stay with the injected client. Other native driver connection policies remain open. |
| SEC11 | P0 | Authentication-state fail-closed enforcement | Existing capability and backend failure tests pass. WeakMap no longer advertises authentication authority because object values may be collected. Distinguishing a rejected stored record from a genuine miss across adapters remains open. |
| SEC12 | P0 | Sensitive metrics and diagnostic redaction | Cluster status contains fixed failure messages. Exception handling remains with the caller. Other metrics and diagnostics remain open. |

### Memoization and runtime efficiency (P12)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| MZ01 | P1 | Configurable memoization capacity | Isolated memoizers support per-bucket entry and aggregate object-bucket limits. Existing defaults stay compatible. |
| MZ02 | P0 | Retained-value byte and object-lifetime audit | Counts can be bounded. Cached object graphs may retain their owners until flush. Byte budgets remain open. |
| MZ03 | P1 | Optional TTL for memoized values | Isolated memoizers accept a finite monotonic TTL and expire entries on access. Verified nulls, scoped values, overlapping work and flush. |
| MZ04 | P1 | Callable fingerprint optimization | Memoizer uses its existing WeakMap for Closure identity. Cold Closure misses improved 66% in the matched component probe. |
| MZ05 | P1 | Reusable explicit memoization identities | `get()` and `getFor()` accept an optional identity scoped to the memoizer, arguments, and object owner. |
| MZ06 | P0 | WeakMap key/value retention-cycle audit | Verified that a cached value referring to its owner holds the bucket until flush. The reference lifecycle is documented. |
| MZ07 | P1 | Concurrent memoized computation semantics | The first published result stays cached. Interleaved computations on separate keys survive within an object bucket. Flush discards earlier publication. |
| MZ08 | P1 | Exception and failure memoization policies | Default retry retained. Opt-in exception caching requires a finite TTL and excludes PHP errors and Runwire cancellation. |
| MZ09 | P0 | Explicit request/job scope lifecycle | Existing Runwire host-supplied request isolation and explicit flush verified. In-flight work cannot repopulate a flushed memoizer. |
| MZ10 | P0 | Runwire 5.0 integration and persistent-worker qualification (P00-02 migration and P12 lifecycle review) | Focused lifecycle and cancellation verification passed. Final hosted Runwire lanes and sustained resource qualification remain separate gates. |

### Observability and operational diagnostics (P13)

| ID | Priority | Candidate / acceptance scope | State |
| --- | --- | --- | --- |
| OBS01 | P1 | Lightweight disabled-metrics path | The facade and any existing atomic capability bypass collection while disabled. Node and tier collectors retain separate ownership. |
| OBS02 | P1 | Operation latency metrics | Pending |
| OBS03 | P0 | Backend timeout and failure classification | Cluster status classifies transport, local cache, cursor/application and unexpected failures. Native timeout classification remains open. |
| OBS04 | P1 | Per-tier hit ratio and promotion metrics | Pending |
| OBS05 | P1 | Resolver computation and stampede metrics | Pending |
| OBS06 | P1 | Eviction and retained-memory metrics | Pending |
| OBS07 | P1 | Cluster consumer lag metrics | Covered by CLU07 in the explicit status snapshot. |
| OBS08 | P2 | OpenTelemetry semantic alignment | Pending |

## 6. Domain-specific implementation and acceptance contracts

### Runwire 5.0 migration and host ownership (P00-02)

- Capture the pre-upgrade baseline first. Use the locally verified upstream `5.0` tag at `4656d6263f4690e70301add8de3efe26b599ed37` and its [migration guide](https://github.com/infocyph/Runwire/blob/4656d6263f4690e70301add8de3efe26b599ed37/docs/upgrade-5.0.rst) as the API reference. Resolve `^5.0` through Composer and record the exact installed version and reference. Check Runwire's 64-bit PHP and `ext-filter` platform requirements in the Runwire-enabled fixture.
- Review `RunwireIntegration`, `RunwireExecutionContext`, `RunwireWorkerIntegration` and their call sites against the tagged context, coroutine, cancellation and worker APIs. Adapt inside the existing bridge where needed. Cover nested context restore and release, concurrent request memoization isolation, cancellation/deadlines, missing-capability and synchronous fallback, maintenance and invalidation task draining, and worker failure propagation. The host supplies context and owns worker and event-loop lifecycle. Keep any 4.x runtime compatibility claim evidence-based and bring any proposed public break to the CacheLayer version review.
- Update the root and fixture manifests, the release workflow labels, the fixture smoke's `InstalledVersions` range check, and active README, integration docs and examples as applicable. Keep historical release instructions versioned. Qualify the existing isolated consumer's smoke, certification and soak on PHP 8.4/8.5/8.6 with lowest and stable dependencies, and separately exercise the production-only consumer without Runwire.

### Native coordination, publication and invalidation

- Preserve PSR facade and optional AtomicCache capability separation. Explicit distinction between miss, cached null, conditional false, contention, deterministic backend error and uncertain mutation outcome. Legacy fail-open behavior remains documented; strict APIs and security-sensitive profiles must not collapse backend failures into normal misses. A successful conditional mutation requires positive native evidence. Never replay ambiguous writes/consumption or caller-owned transactions. Native scope is per process/host, filesystem lock domain, supplied database/collection/Redis slot or declared authoritative topology; no universal distributed guarantee.
- ATM01–05/CLU03/TIR03 share one publication-fence design where native semantics permit. Capture generation/ownership before resolution; prove atomic comparison and publication in same authority domain, including invalidation/clear between validation and write, expired lease, lock loss, ABA, duplicate loaders, tag changes, TTL boundary and backend failure. Separate verification + write is not atomic. A token is fencing evidence only when the destination enforces it. Never resurrect pre-invalidation data; tagged snapshots must preserve original captured generations. Do not allocate permanent unbounded per-key generation state or delete metadata in ways that revalidate old records. If key/namespace fences cannot be supported natively, reject strong mode and retain explicitly weaker disposable-cache semantics.
- Lock wait budget, lease and refresh semantics explicit, monotonic elapsed time where appropriate, native server ownership checks, jitter bounded retries only after proven safe outcomes. Owner token prevents stale release/renew; it does not by itself order writes to an external resource. Strict refresh and conditional mutation use dedicated eligible namespace; no arbitrary tagged CAS guarantee, no read-through upper tiers for strict coordination. Document backend/version/topology-specific guarantee and tests. Include concurrent barrier tests with real separate processes/connections, not only sequential fake clients.

### Freshness and resolver policies

- Separate fresh, stale-usable, hard-expired, invalidated, backend error and refreshing; opt-in soft/hard TTL, maximum stale age and error eligibility. Never serve stale beyond hard expiry or invalidation, on authorization/coordination/replay state, or across tenant/scope. Negative cache distinguishes cached null/not-found from backend failures and legitimate false; no default caching of exceptions.
- SWR/early refresh use explicit host-provided scheduling callback or synchronous fallback with documented behavior; no hidden workers, no false async, no unbounded refresh fanout. One bounded refresh owner where supported, no resolver error masking. Probabilistic refresh/adaptive policy measurable, configurable and bounded; avoid extra RNG/timers for unused policy. Batch remember validates once, fetches once in supported batches, resolves misses only, preserves key/result semantics, bounds resolver work and locks without deadlock. Refresh publication shares ATM safety primitives. Preserve old remember contract and current jitter unless optional policy selected.

### Capacity, local memory and maintenance

- Distinguish disposable cache from authority. Entry, approximate/accounted byte, metadata, deferred batch and lifetime budgets; state explicitly what byte accounting measures and limitations for arbitrary PHP graphs. Expiration cleanup bounded per call or host maintenance, not full scan each read. FIFO vs true LRU documented; do not label FIFO LRU. No silent eviction of live claims/counters/auth state; fail closed or reject configuration when safety cannot be preserved. Test high-cardinality keys/tags, many object buckets, large values, cyclic/reference graphs, TTL expiry, repeated jobs, pressure and clear.
- Native local-value fast path only with equivalent value/copy semantics, serialization restrictions and integrity policy. Preserve encoded path when required; no shallow copy that aliases mutable cached values contrary to contract. Bound stale cleanup, WeakMap pruning, file and SQLite usage, WAL, prune/checkpoint cadence. SQLite stays local filesystem, no network-shared WAL. No worker spawning or vacuum/expensive maintenance on normal read path.

### Tiering, failover and request-local cache

- Preserve authoritative-only atomic delegation and explicit unsupported tiers. Per-tier TTL never extends authority hard expiry; promotions preserve generation, TTL, value identity/integrity policy. Test multiple adapter instances and clients, partial writes, failure before/after promotion, invalidation race, stale lower-tier values, recovery, in-flight resolver and namespace clear. Upper-tier fences must be effective across the declared scope; instance-local fence is not cross-instance proof.
- Failover only for explicitly disposable values and scoped failure classes. Define authority, stale bound, recovery reconciliation, namespace identity, promotion policy and no hidden fallback that changes consistency. Never route security state, counters, locks or strict atomic writes across unrelated stores. No automatic primary election.
- Request memoization uses explicit request/job ownership; isolate tenant/storage identity, preserve null/miss and expiry, invalidate on local writes/deletes/tags/clear and relevant external event contract. No shared mutable state across concurrent Runwire contexts; document external writes and cross-request boundaries. Reuse existing memoization rather than a second unrelated engine.

### Adapters, Node and Cluster

- Actual backend/driver version/capability, storage identity, serializer mode, limits (keys, payload, commands, SQL parameters, packet, request batches), TLS and connection options; preflight invalid input before mutation where possible. Partial bulk success is not all-success, no blind retries. Chunk/pipeline to bound allocations, round trips, response sizes, SQL locks and native command time. Redis EVALSHA/NOSCRIPT fallback only with confirmed missing-script result and correct per-node/slot semantics; no replay on ambiguous failure. Generation clearing must quantify inaccessible no-TTL records and cleanup; do not hide unbounded backend growth. Preserve Memcached TTL threshold/CAS token and tombstone semantics, Mongo write acknowledgement/TTL-index boundaries, PDO transaction ownership/InnoDB, SQLite busy/rollback, APCu process/segment lock domains, Scylla SERIAL/QUORUM LWT opt-in dedicated namespaces. SQL Server native support is exploratory P2, no new driver dependency or unsafe generic PDO emulation.
- Cluster transports distribute invalidations, not values. Maintain commit/outbox ordering, cursor advancement only after successful local application, at-least-once/idempotent application contract, concurrent consumer ownership, durable gap recovery and poison-event clear-before-skip. Dedup/coalescing must not omit invalidations or advance cursor across unseen events. Bound batches, backlog, drain, retention, transport and node maintenance. Lag metrics distinguish unknown/unavailable from zero; health-based bypass needs defined freshness authority, not promise of zero staleness in asynchronous replication. Without reliable authority or timely invalidation, fail/degrade according to explicit disposable policy and TTL budget. Test node outage, restart, reordered/duplicated/invalid events, outbox rollback, retention gap, partial application and recovery. No consensus or shared filesystem replication.
- Node APCu/SQLite generation coherence and invalidation across local instances, native SQLite-only atomic mode and owned transactions retained. Bounded prune/checkpoint/optimize, WAL/disk usage and observed lock duration; document operational capacity and retention tradeoffs. Host schedules maintenance.

### Counters and locks

- Keep separate numeric keyspace. Preserve exact decimal/integer results beyond 2^53 and within PHP/backend signed range, overflow/malformed state handling, explicit absent/initialized and TTL creation semantics. Native atomic bounded updates and compare/reset must be one supported operation, reject unsupported. Fixed window remains current default; sliding TTL opt-in. Redis Cluster counter scripts confined to one qualified slot; no fake cross-slot atomicity. Test exact boundaries, concurrency, expiry, keyspace clear isolation, negative values, errors/uncertain outcomes. No business rate-limiter or payment ledger.
- Lock descriptors identify native authority and scope, effective fallback and limitations. Test stale owners, lease expiry, connection/session replacement, same-session reentry, refresh/release failures and bounded cancellation. Caller owns external operation/fencing integration. Do not call advisory/file lock cross-node authoritative unless topology/domain proves it.

### Serialization, security and memoization

- Preserve current plain/compressed v2 and identity-bound cl3-sig records, HMAC-SHA256 and secure generation entropy. Key rotation design: explicit active write key + bounded accepted read keys, verification before decode, reject unsigned/downgrade/unknown key, constant-time comparison, no secret logging; test compatible rollout/rollback and re-sign policy. New incompatible envelope/default needs major decision. HMAC does not provide confidentiality; optional authenticated encryption only with existing available native facilities, explicit opt-in, justified benefit, vetted AEAD nonce/key management and identity binding; no new extension requirement or homegrown crypto.
- Bound encoded, compressed and decoded bytes, graph depth/node/work, aggregate batch allocation and native backend limits before unbounded allocation where possible; audit recursive/shared references, malformed metadata, decompression amplification, closure/nested objects and allowed_classes policy. Serialization trust boundaries and executable PHP file trust remain explicit; signing does not sandbox execution. Prefer non-executable file storage; private deployment-owned directories, symlink/containment tests and known concurrent hostile-filesystem mutation limits. Do not assert immunity based on prechecks. TLS and credential failures never downgrade silently; diagnostics and metric labels redacted, bounded cardinality.
- Memoization retains process/request isolation, explicit scope and pure-call/identity assumptions. Capacity across live buckets, bytes/entry lifetime, TTL optional, bounded cleanup, WeakMap retention cycles and exceptions audited. Preserve existing FIFO contract unless opt-in alternate; do not cache failures by default. Callable fingerprints and noncryptographic hashes must preserve collision/identity assumptions; no secret or unsafe scope crossing. Test reentrancy, concurrent compute, object destruction, request teardown, cancellation, mutable inputs, large graphs, no active runtime and host-supplied Runwire scope.
- Metrics optional low overhead with existing default preserved in additive release. Reuse collector, avoid timing/formatting/allocations when disabled, bounded counters/labels, explicit export, operation vs key counts, per-tier hits/promotions, eviction, failures, latency, contention, refresh and cluster lag. Unknown outcome not ordinary miss, unknown lag not zero. No monitoring server or new OpenTelemetry package.

## 7. Performance and native release qualification

Use PHPForge PERF-01–07 and existing PHPBench/release-verification tooling. Establish pinned CacheLayer 4.2/main baseline, exact resolved dependencies, PHP/native extension/server versions, production Composer mode, OPcache/JIT, OS/hardware, network, backend config, payload distribution and concurrency. Match semantics (HMAC, compression, TTL, tags, failure policy, authority, serialization and result correctness) before comparing. No cached vs uncached mismatches, disabled security vs enabled security claims or local vs network comparison presented as parity. References installed only in external isolated CI fixture projects.

| Workload | Required measurements and comparison |
| --- | --- |
| Cold bootstrap and first use | Wall/CPU, heap/peak/RSS, loaded files/classes, OPcache, backend initialization |
| Local memory get/set | Native PHP arrays; scalar, array, null, object policy; allocations, copies, CPU and retained bytes |
| APCu | Native APCu; segment scope, contention, hit/miss, atomic-mode overhead and capacity |
| Redis/Valkey single and bulk | Native phpredis; 10/100/1000+ key batches, command count, network bytes/round trips, scripts, limits and topology |
| File/PHP-file/PDO/Mongo/Scylla/Memcached | Matched native/competitor semantics; I/O, latency, CPU, payload, transaction/lock time and real-backend outcomes |
| Tags and clear | Symfony RedisTagAwareAdapter where equivalent; generation round trips, invalidation race, namespace size, orphan storage |
| Tiered and Node | Symfony ChainAdapter/equivalent native composition; APCu/SQLite separately, promotion cost, per-tier hit ratio, WAL/maintenance, fault cases |
| Freshness and memoization | Laravel flexible/memo, Symfony early expiration, native callable; resolver count, stampede, stale bound, scoped correctness |
| Atomic mutations, locks, counters | Matched native operations; concurrent processes, exact outcomes, unknown failures, no unsafe replay, lease timing |
| Payload codec | Signed/unsigned, compression threshold, binary and structured values, hostile size/depth limits, CPU/peak memory and transfer |
| Cluster invalidation | Throughput, event backlog/lag, retention, cursor and gap recovery, transactional outbox, resource/failure stability |
| Persistent worker and representative host | Warm/cold successful RPM, CPU per success, p50/p95/p99, heap/RSS/retention, worker density, connections, network/backend CPU and saturation; read-only consumer fixtures |

- Measure validated complete successful operations, not failed responses or stale results violating the declared contract. A/A variance first, repeated interleaved A/B across realistic concurrency and payload sizes, steady-state and soak; record environment, commands, samples, medians, errors and exact-head artifacts. Default maximum 2% median successful RPM regression on stable critical workloads, target variance <=2.5% where feasible. Noise/inconclusive measurements remain pending, rerun/control rather than weaken gates. Set separate measured workload budgets for CPU, memory, latency, network, backend load and connections; approve any bounded resource/throughput trade explicitly. No unbounded growth, no memory-limit increase to hide problems.
- Measure PHP heap and process RSS separately, allocations where available, retained bytes, metadata, deferred queues, payload/codec cost, native commands and round trips, filesystem operations, DB transaction/locks/WAL, Redis memory and backend pressure. Avoid optimizing PHP at expense of overloaded backend. Optional feature disabled vs enabled, fresh vs warm paths. Count batch operation calls separately from keys processed.
- Keep existing security-standards and release-verification workflows, PHP 8.4/8.5/8.6, PSR compliance, real-backend/Runwire integration, documentation/examples and existing benchmarks. Explicit native matrix includes Redis/Valkey/Cluster, Memcached, APCu, memory/WeakMap/shared memory, file/PHP files, SQLite/PDO MySQL/MariaDB/PostgreSQL, MongoDB, Scylla/Cassandra, null/tier/Node/Cluster and transports where relevant. Generic PDO unsupported atomics stay unsupported. Recheck upstream PHP 8.6 Scylla/Mongo limitations; record exact blocker, not false green. Require backend-specific tests for newly exposed guarantee, concurrent/fault injection, clock/expiry, invalidation and security properties. Existing narrowly scoped skip not broadened.
- Source/Composer gates, all required QA/analyzer/native/PSR checks and release evidence green at exact final revision before readiness; no unsupported global performance/security claims. Publish scoped comparison and support matrix and known limitations. Do not call a microbenchmark or passing analyzer proof of universal fastest or most secure.

## 8. Execution tracker, review and evidence

One coherent batch per commit, tracker synchronized. Before batch identify source paths/callers, existing contracts, scope and applicable rule rulings (EXEC-01); update during work (EXEC-02); record exact-head checks, failures and proof (EXEC-03). Retain stable IDs and map overlapping tasks to one canonical owner, with separate evidence for each contract. Continue independent work without repeated audits; correct failures promptly. No blanket skips, baselines or weaker thresholds. Keep tracker and historical evidence until explicit cleanup authorization after qualification.

| Batch | Scope | Rules / boundary | Required evidence | State | Commit / CI |
| --- | --- | --- | --- | --- | --- |
| PLAN-01 | Pinned main, master plan and full inventory | EXEC-01/03, CORE, CONFIG dependency boundary | Branch ancestry, read-back, only plan changed, Composer unchanged | Initial planning commit | `b74e064` |
| PLAN-02 | Runwire 5.0 exception and source reduction | EXEC-01–03, COMPAT-01/02, STRUCT-02–05/08, CONFIG-02 | Installed engineering guide, upstream 5.0 tag and integration surface reviewed. Source baseline and inventory verified. | Reviewed | `02650f2` |
| P00-01 | Pre-upgrade baseline, contract/version and qualification budgets | PERF-01–07, MEM-09, DATA, COMPAT | Native baseline on PHP 8.5.4, source snapshot and repeated Runwire 4.2 consumer certification | Runtime baseline captured. Psalm findings and broader performance qualification remain open. | Runtime source at `b74e064` |
| P00-02 | Optional Runwire 5.0 migration after baseline capture | COMPAT-01/02, STRUCT-02/04, CONFIG-02, OPS | Allowed Composer delta, focused lifecycle regressions, stable and lowest isolated consumers, production-only smoke and strict docs build | Verified locally and in hosted CI. | `02650f2` |
| P01-01 | Baseline diagnostics, PDO and Redis return contracts, fixture input boundaries and Memcached type model | FLOW-02, TYPE, SEC, DATA-02/03 | PHPStan, Psalm, native backend regressions and exact Memcached signature | Verified locally and in hosted CI. | `02650f2` |
| P02-01 | Consolidate array reads, tag validation and backend failure handling | COMPAT-02, STRUCT-02–05/07–11/13, PERF | Array and tagged read regressions, backend failure metrics, byte and file deltas, matched reads | Verified locally and in hosted CI. | `02650f2` |
| P02-02 | Consolidate PSR bulk key validation and result conversion (OPT05/11) | COMPAT-02, MEM-01, PERF | Iterable string and numeric keys, duplicates, null versus miss, validation before I/O, matched bulk reads | Focused validation complete. | Bulk consolidation batch |
| P02-03 | Reuse resolver publication, Memcached expiry and facade owners (OPT06/23) | STRUCT-02–05/08, COMPAT-02, DATA-03/06 | Remember lock outcomes, native expiration, MongoDB URI factory, metrics, static analysis and footprint | Full host commit gate and direct MongoDB URI smoke passed. | `ac05d2c` |
| P04-01 | Keep array conditional mutations atomic across serialization callbacks (ATM12) | CORE-01, DATA-06, COMPAT-02 | Fiber barriers for insert, replace, tag invalidation, consumption and deferred writes | Full host commit gate passed. | `3aa9548` |
| P04-02 | Fence process-local resolver publication (ATM01–05) | CORE-01, DATA-06, MEM-07, PERF, COMPAT-02 | Fiber interleavings, leases, exception release, invalidation, conditional writes and active limit | Full host commit gate and strict Sphinx passed. | `7ded80c` |
| P04-03 | Fence Node SQLite publication and preserve prepared-statement ownership (ATM01–05, CLU03) | DATA-01/06/07, MEM-07, PERF, COMPAT-02 | Independent SQLite connections, ownership after lease expiry, consumed invalidation, durable tag checks and suspended encoding | Full host commit gate and strict Sphinx passed. | `0ad7809` |
| P04-04 | Preserve WeakMap atomic read and publication boundaries (ATM12, SEC11) | DATA-06, MEM-07, SEC | Invalidated encoded and weak values, suspended claim/consume/compare callbacks, and authentication capability | Full host commit gate, 36 focused tests and 163 assertions, and clean strict Sphinx passed. | `fcf468d` |
| P05-01 | Resolver lock and jitter options (POL05/06) | COMPAT-02, DATA-06, CONFIG-02 | Default and custom wait/lease, TTL safety, invalid option rejection and Sphinx | Verified locally and in hosted CI. | `02650f2` |
| P05-02 | Bound batch resolution and reuse ordinary per-key publication (POL09) | MEM-01/07, DATA-06, COMPAT-02, PERF | Cached nulls, numeric keys, duplicates, up-front validation and partial completion | Full host commit gate and strict Sphinx passed. | `52d0ee8` |
| P05-03 | Complete explicit freshness, scheduling, negative TTLs and probabilistic refresh (POL01–04, POL07/08/10) | COMPAT-02, DATA-06, MEM-07, OPS, PERF | Persistent record compatibility, hard expiration, expired or superseded queued work, accepted resolver failures, cancellation, negative TTL, adaptive observation and legacy-path throughput | Full host commit gate, both hosted workflows, CodeQL, and extracted production consumer passed. | `502179b` |
| P06-01 | Configurable deferred entry limit and retry safety (MEM06) | MEM, DATA-01/06, COMPAT-02 | Capacity, replacements, nested commit, SQLite rollback and retry | Verified locally and in hosted CI. | `02650f2` |
| P06-02 | Disposable array-cache entry and byte limits, FIFO and separate tag limits (MEM01/02/04/08) | MEM, DATA-06/07, PERF-07, COMPAT-02 | Capacity and authority tests, 100,000-write pressure run, matched default writes | Host and hosted verification passed. | `45a377c` |
| P06-03 | Bounded WeakMap reference cleanup and preservation on failed replacement (MEM03/07, OPT16) | MEM-07, DATA-06, PERF-07, COMPAT-02 | Collected-object pressure, live object identity, invalid replacement and interleaved reads | Full host commit gate passed. | `8334be9` |
| P07-01 | Fence same-instance tier promotion across overlapping mutations (TIR02/03) | DATA-06, PERF, STRUCT, COMPAT-02 | Single/batch lower-tier reads, delete and tag invalidation, clear overtaking a save, reconciliation and matched reads | Full host commit gate passed. | `dff2458` |
| P08-01 | Bound facade batch admissions and expiring Redis/Valkey pipelines (ADP02/03 and OPT13) | TYPE, DATA-02/03, MEM-01, PERF, COMPAT-02 | Bounded generators, no mutation on rejection, cluster group limits, native TTL writes, partial failures, matched default paths | Full host commit gate, 125 focused tests, and strict Sphinx passed. Native sample evidence below. | `0eef57a` |
| P08-02 | Qualify native ScyllaDB on PHP 8.6 from pinned upstream source (ADP11) | COMPAT-01, CONFIG-01/02, FLOW-02 | Build loadable module and exercise CQL, tags, clear, conditional writes, consume and TTL with a real service | Local PHP 8.6.0 build, native smoke, and full host commit gate passed. Hosted source-build lane added. | `84e76dc` |
| P08-03 | Classify failed Redis Cluster batches during slot migration (ADP06, ATM10) | DATA-02/03, TYPE, COMPAT-02 | Split-slot read failures, fail-open fallback, recovery through `ASK` and `MOVED`, and atomic updates after relocation | Three native Redis 8.10 primaries, the real-cluster smoke, 20 focused tests with 58 assertions, and clean strict Sphinx passed. | Redis Cluster redirection batch |
| P09-01 | Redis Stream read classification, recovery preservation and status (CLU06/07/10, OBS03/07, SEC12) | DATA-02/03, OBS-01, TYPE, COMPAT-02 | Native Redis error and empty replies, cursor and local state, lag transitions, redaction and Sphinx | Full host commit gate and strict Sphinx passed. | `201311b` |
| P09-02 | Guard SQLite cursor advancement, initialization and recovery against a stale position (CLU08) | DATA-01/06, COMPAT-02, TYPE | Separate SQLite connections, deterministic replay barrier, existing recovery and outbox regressions | Full host commit gate passed. | `5a1930e` |
| P09-03 | Repair replay ordering and add optional lag limits and coalescing (CLU01/02/04/05/09/10) | DATA-01/02/06, OBS-01, PERF, COMPAT-02 | Origin replay after local failure, origin marker collision, maximum origin length, group failure retry, pending lag and native retention recovery | Full host commit gate, strict Sphinx, and native Redis replay measurements passed. | `4f666f7` |
| P09-04 | Preserve upper-tier invalidations and qualify configurable promotion (CLU11, TIR01/04/05 and ADP12) | DATA-06/07, PERF, COMPAT-02 | Native APCu absent and duplicate keys, suspended SQLite reads and upper writes, independent tier peers and TTL bounds | Full host commit gate, 161 focused tests, and matched component samples passed. | `b868300` |
| P10-01 | Monotonic lock polling and shared PDO acquisition loop (CNT09 and ATM11) | DATA-02/03, PERF, COMPAT-02 | Native lock handling, contention deadline regression, Sphinx and static analysis | Host and hosted verification passed. | `439ac5b` |
| P10-02 | Redis and Valkey value-with-TTL initialization (CNT02 and CNT06) | DATA-02/03/06, TYPE, COMPAT-02 | Native regressions, existing contention/expiry/overflow tests, ACL documentation | Host and hosted verification passed. | `53509ff` |
| P10-03 | Add Redis Cluster counters, exact bounds, and conditional reset (CNT01/03/04/06) | DATA-02/03/06, TYPE, COMPAT-02 | Three native primaries and separate clients, signed integer boundaries, exact compare, fixed TTL, malformed state, and wrong-type read replies | Full host commit gate, native cluster smoke, 53 focused tests and 193 assertions, and clean strict Sphinx passed. | `bd7c339` |
| P10-04 | Add opt-in sliding counter expiry and qualify lease loss (CNT05/08/10) | DATA-02/03/06, TYPE, COMPAT-02 | Atomic value and expiry, exact signed addition, overflow and rejected TTL without mutation, native Redis and Valkey lease replacement | Full host commit gate, 61 focused tests and 254 assertions, 578 boundary and randomized native Redis Cluster cases, and clean strict Sphinx passed. | `b8f4645` |
| P11-01 | Compatible rotation of integrity keys for persisted cache records (SEC01) | SEC, COMPAT-02, DATA-06 | Active-key writes, reads with previous keys, identity binding, rollback and configuration validation | Host and hosted Release Verification passed. The next push superseded Security & Standards. | `94bc745` |
| P11-02 | Wire-size compression crossover, compatible formats and closure decode reuse (SEC02/04–06, OPT03/18) | SEC-04, TYPE, MEM-01, PERF, COMPAT-02 | Fit at the configured signed-record limit, bounded gzip decode, undefined version rejection, closure fixtures and Sphinx | Full host commit gate and strict Sphinx passed. | `43b9c82` |
| P11-03 | Reject linked cache data and unsafe Redis-compatible DSN forms (SEC08–10) | SEC, TYPE, DATA-02, CONFIG | Linked regular data and tag fixtures with strict and default behavior, unsupported transport forms, and incomplete credentials | Full host commit gate, 39 focused tests and 153 assertions, clean strict Sphinx, and extracted production consumer passed. | `aa37080` |
| P12-01 | Bound isolated memoization and preserve request/flush ownership across Fibers (MZ01/02/06–10) | MEM-07, OPS, PERF, COMPAT-02 | Concurrent same-key and distinct-key results, thrown callbacks, weak ownership, limits and Runwire Fibers | Full host commit gate passed. | `19ff4e0` |
| P12-02 | Add isolated memoizer expiry, identities and failure policy (MZ03/04/05/08) | MEM-07, OPS, PERF, COMPAT-02 | Monotonic expiration, cached nulls, exceptional completion, cancellation, overlapping publication, flush, and argument and owner isolation | Full host commit gate, 65 focused tests and 366 assertions, clean strict Sphinx, and matched component samples passed. | `b89b3f3` |
| P13-01 | Collector bypass for facade and atomic operations (OBS01 and OPT21) | OBS-01, PERF, COMPAT-02 | Toggle with existing atomic capability, default-path throughput and strict Sphinx | Host and hosted Release Verification passed. The next push superseded Security & Standards. | `e06c170` |
| P16-01 | Archive exclusions and extracted production consumer | CONFIG-01/02, OPS | Composer ZIP allowlist and isolated `--no-dev` consumer | Verified locally. Hosted release verification passed. | `02650f2` |

For every completed ID record canonical batch, existing/new contract, native support matrix, touched paths/tests, source and runtime resource delta, evidence revision/workflow, unresolved limitations and approved compatibility decisions. Reconcile all 106 IDs + 25 OPT before release. Document external blockers without adding dependencies, changing another repo or pretending unavailable native coverage.

### P00 evidence

- PHPForge `dev-main` at `c04e4e6134d4365198a79e69d64557754dce5e1f` resolved its expected configuration. `composer ic:test:code` passed 531 tests and 2,133 assertions on PHP 8.5.4 with APCu enabled and isolated MySQL, MariaDB, PostgreSQL, SQLite, MongoDB replica-set, Redis, Valkey, Memcached and ScyllaDB Alternator fixtures. The initial sandbox QA run could not start Pest with CLI APCu disabled and reported 83 Psalm findings on unchanged PHP source. Resolve those findings under P01 with existing detector settings.
- Runwire 4.2 smoke, certification and soak passed on the host. Three 4,000-operation certification samples had zero request errors and integrated/control RPM ratios of 0.898–0.904. Treat those short samples as local diagnostics. The full native-driver, sustained throughput and cross-version baselines still need qualification.
- Composer resolved `infocyph/runwire` 5.0 at `4656d6263f4690e70301add8de3efe26b599ed37`. The package set and every other resolved version and reference matched the pre-upgrade lock. The existing bridge uses the same upstream context, scope and worker APIs. Production source delta for P00-02 is zero.
- The Runwire 5 integration suite passed 31 tests and 231 assertions. Stable and lowest consumer lanes passed smoke, certification and soak on host PHP 8.5.4 and container PHP 8.4.26 and 8.6.0. Each soak validated 2,277 requests and exercised cancellation and deadline cases. The isolated production-only consumer and strict Sphinx build passed. Hosted results and workload-specific sustained budgets remain pending.

### Source and qualification evidence

- P01-01 preserves native Memcached CAS token types and PHPForge's detector settings. The Psalm configuration imports the installed PHPForge checks and uses the repository's existing Memcached stub. Fixture signing keys are generated outside the timed benchmark methods. The PDO subprocess selects fixed event data from a named scenario, and cache race subprocesses validate their numeric worker ordinal separately from the JSON connection configuration. These fixtures preserve independent-process ordering, rollback, and cache race coverage. Psalm and PHPStan pass with the production decoder and rules intact.
- P02-01 removed `CacheTagSnapshots` and reused the existing cache result owner. Reads still fetch tag generations once per batch, preserve numeric logical keys and reject stale snapshots. Array bulk and single paths share record hydration. The working tree has 117 production PHP files and 547,549 bytes. On PHP 8.5.4 with CLI OPcache disabled, five interleaved samples per lane of validated 100-key memory reads measured +11.06% plain and +8.86% tagged median RPM. A/A differences were −1.55% and −0.39%. Earlier read samples had unchanged peak allocated heap. Sustained and native-backend comparisons remain pending. The proposed Runwire memoizer consolidation was dropped after the request-scope sample regressed.
- P02-02 removed a second facade key-format pass and a temporary result index. Focused tests passed 66 tests and 360 assertions. In five interleaved samples on PHP 8.5.4 with CLI OPcache disabled, validated 100-key memory reads measured +8.18% median RPM for plain string keys and +5.80% for tagged numeric-string keys versus `53509ff`. A/A differences were +0.30% and +0.53%, with unchanged peak allocated heap. The candidate uses 117 production PHP files and 551,939 bytes.
- P02-03 removed internal `MemcachedExpiration`, `MongoDbClientFactory` and `CacheMetricsSnapshot`. The Memcached value guard owns the existing 30-day expiration rule. The facade owns MongoDB URI construction and metric snapshots. The lock-acquired and lock-timeout resolver paths share publication, and acquired locks are still released in `finally`. Focused native cache and lock tests passed 72 tests and 267 assertions. PHPStan and Psalm passed. The batch reduces production source by three files and 1,371 bytes to 114 files and 563,765 bytes.
- P04-01 reproduced four conditional mutation failures with cooperative Fibers on one array adapter instance. It rechecks the observed raw record after hydration, rechecks liveness and tag generations after replacement encoding, and preserves writes queued while a consume is suspended. Focused validation passed 30 tests and 184 assertions. The default scalar path skips callback-specific rechecks. The first default compare-and-set sample exposed a 5.44% regression. After narrowing the rechecks, the recorded difference was −1.49%, with +4.86% A/A variance. The claim/consume result was +4.26%, with +0.70% A/A variance. The noisy compare-and-set result remains inconclusive.
- P04-02 stores each live reservation in its existing array data slot before resolving. Delete, clear and replacement revoke the slot. Publication checks ownership, lease, captured tags and deferred values after encoding. Each call releases its reservation and a fixed 128-resolver cap bounds the active set. Readers continue to use the ordinary record format. The guarantee applies to a shared array adapter instance. Focused validation passed 63 tests and 321 assertions. Seven interleaved PHP 8.5.4 samples against `8334be9` measured −1.59% for compare-and-set, −0.57% for claim/consume and +0.36% for single writes. The bulk callback regressed by 3.76%. Keeping the explicit short-circuiting loop brought 100-key writes to −1.74% in a matched rerun. A/A differences were below 0.43%.
- P04-03 stores the SQLite lease in the existing data row and uses an owned transaction for guarded publication. Independent connections verified revocation by writes, deletes, clears, and tags. Consuming a key invalidation revoked an already-running local resolver. A separate Fiber regression showed that encoding during PDO parameter binding could redirect a write to a different key. Encoding now completes before binding. The focused run passed 119 tests and 522 assertions. Nine interleaved PHP 8.5.4 samples against `502179b` measured −0.89% for validated SQLite writes with −0.36% A/A variation.
- P05-01 preserves default `remember()` behavior and adds opt-in jitter and lock timing settings. P06-01 bounds pending keys per adapter, preserves replacements and new entries across an in-flight flush, and keeps Node SQLite entries queued after a failed transaction. Other memory candidates remain open.
- P05-02 shares single-key lock, tag and publication behavior with bounded batch resolution. Focused resolver, lock and namespace tests passed 44 tests and 181 assertions. Seven interleaved validated PHP 8.5.4 component samples against `ac05d2c` measured +9.01% for a batch of 100 cached keys compared with 100 individual calls, and −1.89% for a single hit with −1.23% A/A variation. The batch adds 2,209 production bytes and keeps the file count at 114.
- P05-03 adds `FreshnessPolicy` and moves resolver behavior into one facade trait so freshness, batch and ordinary resolution share lease and publication checks. Persisted records keep their original format. Stale fallback is allowed only for an accepted resolver failure with a live cache hit after revalidation. Scheduling and admission remain host-owned. Focused tests passed 101 tests and 608 assertions. Seven interleaved PHP 8.5.4 samples against `52d0ee8` measured −0.41% single hits, +0.51% for 100-key batch hits and −0.26% for a delete followed by resolution after an immediate lock refusal. A/A differences were at most 0.41%. The batch adds 8,213 production bytes and two files, bringing the total to 574,187 bytes in 116 files.
- P16-01 found local tooling trees and dependencies in a Composer archive. Export rules now exclude local metadata, generated graphs, the local lock file and installed dependencies. The rebuilt ZIP contains 123 entries and is 159,150 bytes. Every production file matches the working tree byte-for-byte. The extracted archive passed the isolated production-only consumer smoke with Runwire absent.
- The preceding host release-guard run passed Pest with 535 tests and 2,164 assertions. Its single Psalm finding was resolved in P01-01. Independent PSR-6/16 suites on PHP 8.5.4 completed with 338 tests, 469 assertions and the two existing long-key skips. Strict Sphinx passed. Hosted release readiness is tracked in draft PR #39.
- Groundwork commit `02650f2871843c7457f1fd1da7c8fe515edf7905` passed the normal pre-commit hook and [Security & Standards](https://github.com/infocyph/CacheLayer/actions/runs/52081111124) and [Release Verification](https://github.com/infocyph/CacheLayer/actions/runs/52081110644) on draft PR #39.
- P06-02 bounds disposable array storage while leaving default capacity and atomic support intact. A 100,000-write pressure run with a 1,024-entry and 400,000-byte budget retained 560 entries and 399,918 encoded bytes. PHP heap grew 14,672 bytes after warm-up. In seven interleaved default-path samples on PHP 8.5.4, median successful RPM changed by +2.33% for single writes and −1.20% for 100-item batches versus `02650f2`. A/A differences were −0.04% and −1.04%. This batch adds 3,555 production bytes and keeps the file count at 117. Encoded record accounting excludes PHP container overhead, tag metadata and pending writes.
- P06-03 confines weak-reference housekeeping to at most 16 entries per sweep. Five interleaved verified reads on PHP 8.5.4 measured +1.10% for scalar-only storage, −1.72% with one live object, +19.00% with eight and 17.51 times the original throughput with 512. A/A differences were +1.41%, −1.75%, +0.05% and +2.11%, respectively. This change bounds per-sweep work and removes collected-object metadata during write-heavy workloads. Live objects and encoded scalar entries have independent lifetimes.
- P07-01 reproduces stale promotion after an overlapping delete and an older promotion reopening upper tiers after a clear. The adapter captures the mutation version before each lower-tier read and bypasses upper tiers during in-flight mutations. A late promotion must leave the upper tiers bypassed. Focused tiered, Node and related tests passed 137 tests and 622 assertions. Seven interleaved validated PHP 8.5.4 samples against `7ded80c` measured +2.08% for upper-tier hits and +1.44% for promotions after removing the extra promotion closure. A/A differences were −2.25% and −0.37%, respectively.
- P08-01 bounds configured bulk admissions before adapter I/O and limits commands per enabled Redis pipeline. In seven matched samples against `4f666f7`, default 10-key and 100-key expiring writes changed −1.16% and +2.06%. A/A differences were −1.81% and +2.75%, so the 100-key result remains inconclusive. Four 25-command pipelines were 18.16% slower than one 100-command pipeline on this loopback fixture. The optional cap trades round trips for bounded command count.
- P09-01 reproduced Redis read failures treated as empty history. With native phpredis 6.2.0, empty stream reads returned arrays and failed reads returned false. The transport now detects failures before recovery can clear local data or change cursor progress. Status calculates oldest retained pending age with at most one extra bounded read. Focused tests passed 64 tests and 265 assertions. [Redis XREAD](https://redis.io/docs/latest/commands/xread/) and [Redis XRANGE](https://redis.io/docs/latest/commands/xrange/).
- P09-02 reproduced a slow consumer overwriting later progress using two runtimes and distinct SQLite connections. The cursor now compares the previous position in the update statement. Recovery and operator skips also preserve a newer cursor. The schema and cursor interface remain compatible. Focused cluster tests passed 32 tests and 152 assertions.
- P09-03 reproduced stale origin state after a publish-first local failure and an outbox marker matching a real node ID. Both now replay using the existing event fields. Repeated native Redis Stream workloads validated 336,000 events across 28 samples and 336 complete retention gaps. Median default replay throughput changed by +3.16% against `0ad7809`, with +2.47% A/A variation. Coalesced replay delivered 3.33 times the current default throughput in this local repeated-key workload. Focused tests passed 83 tests and 391 assertions.
- P09-04 reproduced a failed consumer batch when APCu reported already-absent keys and an older Node result could reappear in L1 after invalidation during hydration or promotion. The APCu adapter now checks for remaining entries and Node fences both interleavings. Focused tests passed 161 tests and 719 assertions. Seven matched legacy-tier samples against `84e76dc` measured +1.02% for upper hits and −0.04% for promotion. A/A differences were +1.07% and +0.44%, respectively.
- P10-01 preserves the immediate first attempt and native ownership checks. The retry loop uses elapsed monotonic time, clamps sleeps and returns before issuing another attempt at an expired deadline. The PDO regression holds a successful second outcome behind contention and verifies that a one-millisecond budget leaves it unused. Focused lock and cache tests passed 35 tests and 141 assertions. The common native acquisition loop removes 634 production bytes from the capacity batch.
- P10-02 reproduced a partial mutation on both native providers when the first counter update succeeded and expiration was rejected. Initialization now stores the exact decimal value and TTL in a single server command. Updates retain native integer arithmetic, the existing expiration, and one client round trip. The focused native run passed 7 tests and 41 assertions, including separate-process contention. Counter-only ACLs must allow `SET` on the counter namespace. [Redis SET](https://redis.io/docs/latest/commands/set/) and [Valkey SET](https://valkey.io/commands/set/).
- P11-01 keeps the existing authenticated envelope. Operators can deploy readers that accept both keys before switching writes. Previous keys enable read compatibility only, and ordinary overwrites or expiry retire old records. Focused tests cover active-key writes, rollback reads, unchanged identity binding, sensitive configuration parameters and invalid lists.
- P11-02 reproduced a signed write rejected at a limit that accommodated the plain record. Compression now compares the full record markers and Base64 size before choosing gzip. Unknown formats still miss. Closure decoding reuses its first Base64 result. Focused payload, containment and closure tests passed 62 tests and 224 assertions. Byte limits still allow trusted application callbacks to allocate their own memory.
- P12-01 reproduced six memoization races across Fibers and flush. Memoizer and OnceMemoizer preserve the first published result and reject publication across flush. OnceMemoizer uses the cache array's insertion order for eviction. Focused memoization and Runwire tests passed 61 tests and 341 assertions. Seven interleaved validated samples on PHP 8.5.4 measured −0.05% for static memo hits, +0.25% for object hits and 2.15 times the original throughput for once misses at capacity. A/A differences were below 0.27%.
- P12-02 interleaved seven validated samples per lane on one pinned PHP 8.5.4 CPU with CLI OPcache. A/B was +2.98% for static hits, +0.67% for object hits and +66.14% for cold Closure misses. A/A was +1.95%, −0.75% and −3.42%. Treat warm-hit differences as close to host variation and use the cold result for this fingerprint decision.
- P14/P16 host checked the `aa37080` Composer ZIP against Git. Its 117 PHP files matched byte-for-byte and only the production manifest and five project documents accompanied them. The 171,094-byte archive installed with `--no-dev` and passed the isolated cache and expiring memoizer smokes on PHP 8.5.4. Hosted Release Verification, Security & Standards, and CodeQL passed for that commit. The production consumer did not install Runwire.
- P15 compared the pinned main baseline with `bd7c339` on PHP 8.5.4 with CLI OPcache, two pinned workers in separate cache namespaces, and dedicated loopback Redis 8.10. Each request checked an eight-key bulk result, a request-owned memoizer, tagged and cached resolver reads, and periodic write/read and delete pairs. Three interleaved rotations per lane, each with eight measured seconds after warmup, validated 4,324,365 requests. Redis was −1.52% A/B and −1.00% A/A. SQLite-only Node Cache was +4.82% A/B and −0.43% A/A. Memory's first controls exceeded the variance target. Its ten-second repeat measured +10.96% A/B and −0.14% A/A. Peak allocated PHP heap stayed at 10 MiB in the initial comparison. These local workloads do not cover every backend, external comparators, or sustained production-equivalent qualification.
- P14 review of PR #39 separated native replies from deliberately mixed user values. PDO lock acquisition and SQLite cursor and reservation reads now check typed native replies at the boundary. Redis counter scripts require an array or integer reply, and expiring memoization documents the private bucket invariant. The remaining original alerts concern user values in the facade, resolver, memoizer storage and tests. Their runtime contracts preserve arbitrary PHP values allowed by the cache policy. The full host gate and 196 focused tests with 798 assertions passed at `b295ffa`. All 17 reviewed threads were resolved on that revision.
- P13-01 preserves the default collector and the metrics interface used by third-party facades. Focused tests passed 35 tests and 154 assertions. In seven interleaved PHP 8.5.4 samples of validated memory-cache reads with CLI OPcache disabled, median RPM changed −0.22% with metrics enabled and +4.29% with metrics disabled versus `94bc745`. The A/A difference was +0.20%. These are component measurements.

## 9. Open risks and decisions

- CacheLayer 4.3 remains the proposed compatible target for DBLayer's `^4.2` range. Incompatible adapter, record, default or atomic contracts require a CacheLayer major-version decision, a migration plan and consumer compatibility evidence.
- Reconcile source growth against the pinned baseline after each phase. Prefer an existing path or a narrower candidate when the same contract can be delivered with less code.
- Strict key invalidation and lock-to-publication fencing may be impossible across independent backend domains. Scope guarantees to actual authority, reject unsupported strict operation, preserve documented eventual disposable-cache modes.
- Scylla [v1.5.1](https://github.com/he4rt/scylladb-php-driver/releases/tag/v1.5.1) has PHP 8.4 and 8.5 Ubuntu binaries. The pinned source preset passed real CQL and LWT against ScyllaDB 2026.2 locally and in the [PHP 8.6 hosted lane](https://github.com/infocyph/CacheLayer/actions/runs/52243557159/job/161558348506) at `84e76dc`. The existing PHP 8.6 lowest MongoDB dependencies still require native qualification before the current exception can be removed.
- Authenticated encryption, SQL Server atomics, adaptive refresh and other P2 candidates must earn scope, complexity and dependency-free implementation; preserve explicit disposition.
- Continue with the source audit and consolidation. Release decisions require the remaining native, performance and exact-revision hosted evidence.
