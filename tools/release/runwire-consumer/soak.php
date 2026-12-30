<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration;
use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\Runtime\RequestExecutionPolicy;
use Infocyph\Runwire\RuntimeCapabilities;
use Infocyph\Runwire\RuntimeContext;

const SEQUENTIAL_REQUESTS = 2_048;
const CONCURRENT_REQUESTS = 256;
const MAX_MEMORY_GROWTH_BYTES = 8_388_608;

$duration = getenv('CACHELAYER_SOAK_SECONDS');
if ($duration !== false && (preg_match('/^[0-9]{1,4}$/D', $duration) !== 1 || (int) $duration > 3_600)) {
    throw new InvalidArgumentException('CACHELAYER_SOAK_SECONDS must be an integer from 0 through 3600.');
}

$runtime = RuntimeContext::fromCapabilities(
    new RuntimeCapabilities(
        driver: RuntimeDriver::NATIVE,
        persistentProcess: true,
        persistentApplication: true,
        runwireLoopAvailable: true,
        supportsRunwireCoroutines: true,
    ),
    'cachelayer-soak',
    workerSlot: 0,
    generation: 1,
    concurrent: true,
);
RunwireIntegration::bind($runtime);

$cache = Cache::memory('runwire-soak', maxEntries: 1_024, lru: true);
$startMemory = memory_get_usage(true);
$started = hrtime(true);
$finishAfter = $started + (int) $duration * 1_000_000_000;
$errors = 0;
$cancellations = 0;
$deadlines = 0;
$validated = 0;

for ($index = 0; $index < SEQUENTIAL_REQUESTS || hrtime(true) < $finishAfter; ++$index) {
    $deadlineCase = ($index % 257) === 0;
    $cancellationCase = !$deadlineCase && ($index % 223) === 0;
    $policy = $deadlineCase
        ? new RequestExecutionPolicy(maxExecutionSeconds: 0.001)
        : new RequestExecutionPolicy();
    $start = $deadlineCase
        ? (int) hrtime(true) - 2_000_000
        : null;
    $request = RequestContext::create($runtime, $policy, startNanoseconds: $start);

    try {
        if ($deadlineCase) {
            try {
                new CoroutineRuntime()->runRequest(
                    $request,
                    static fn(CoroutineScope $scope): bool => RunwireIntegration::share(
                        $request,
                        $scope,
                        static function (): bool {
                            RunwireIntegration::checkpoint();

                            return true;
                        },
                    ),
                );

                throw new RuntimeException('Expired request unexpectedly completed during soak.');
            } catch (CancelledException) {
                ++$deadlines;
            }

            continue;
        }

        if ($cancellationCase) {
            try {
                new CoroutineRuntime()->runRequest(
                    $request,
                    static fn(CoroutineScope $scope): bool => RunwireIntegration::share(
                        $request,
                        $scope,
                        static function () use ($request): bool {
                            $request->cancel(CancellationReason::HOST_CANCELLED);
                            RunwireIntegration::checkpoint();

                            return true;
                        },
                    ),
                );

                throw new RuntimeException('Cancelled request unexpectedly completed during soak.');
            } catch (CancelledException) {
                ++$cancellations;
            }

            continue;
        }

        if (($index % 191) === 0) {
            ++$errors;

            throw new RuntimeException('intentional soak failure');
        }

        RunwireIntegration::share(
            $request,
            null,
            static function () use ($cache, $index, &$validated): bool {
                $tenant = $index % 64;
                $key = 'tenant-' . $tenant . '-request-' . $index;

                $memoized = memoize(static fn(int $value): int => $value + 1, [$index]);
                if ($memoized !== $index + 1 || memoize(static fn(int $value): int => $value + 1, [$index]) !== $index + 1) {
                    throw new RuntimeException('request memoizer leaked or failed');
                }

                $item = $cache->getItem($key)->set($index)->expiresAfter(30);
                if (!$cache->saveDeferred($item) || !$cache->commit() || $cache->get($key) !== $index) {
                    throw new RuntimeException('deferred cache write failed during soak');
                }

                ++$validated;

                return true;
            },
        );
    } catch (Throwable $exception) {
        if ($exception->getMessage() !== 'intentional soak failure') {
            throw $exception;
        }
    } finally {
        if (!$request->completed()) {
            $request->complete();
        }
    }
}

$coroutines = new CoroutineRuntime();
$completedTasks = $coroutines->run(
    static function (CoroutineScope $scope) use (
        $runtime,
        $cache,
        &$validated,
    ): int {
        $tasks = [];
        for ($index = 0; $index < CONCURRENT_REQUESTS; ++$index) {
            $tasks[] = $scope->spawn(
                static function () use (
                    $runtime,
                    $scope,
                    $cache,
                    $index,
                    &$validated,
                ): bool {
                    $request = RequestContext::create($runtime);

                    try {
                        return RunwireIntegration::share(
                            $request,
                            $scope,
                            static function () use (
                                $scope,
                                $cache,
                                $index,
                                &$validated,
                            ): bool {
                                $tenant = $index % 16;
                                $key = 'concurrent-' . $tenant . '-' . $index;
                                $memo = memoize(static fn(int $value): int => $value * 2, [$index]);
                                $scope->yieldNow();
                                if (memoize(static fn(int $value): int => $value * 2, [$index]) !== $memo) {
                                    throw new RuntimeException('concurrent request memoizer leaked');
                                }

                                $item = $cache->getItem($key)->set($memo);
                                if (!$cache->saveDeferred($item) || !$cache->commit() || $cache->get($key) !== $memo) {
                                    throw new RuntimeException('concurrent deferred cache write failed');
                                }

                                ++$validated;

                                return true;
                            },
                        );
                    } finally {
                        if (!$request->completed()) {
                            $request->complete();
                        }
                    }
                },
            );
        }

        $completed = 0;
        foreach ($tasks as $task) {
            if ($task->await() !== true) {
                throw new RuntimeException('Concurrent soak task did not validate its request.');
            }
            ++$completed;
        }

        return $completed;
    },
);

RunwireIntegration::release($runtime);
gc_collect_cycles();
$memoryGrowth = max(0, memory_get_usage(true) - $startMemory);

$report = [
    'php' => PHP_VERSION,
    'runwire' => Composer\InstalledVersions::getPrettyVersion('infocyph/runwire'),
    'sequential_requests' => $index,
    'concurrent_requests' => CONCURRENT_REQUESTS,
    'intentional_failures' => $errors,
    'cancellations' => $cancellations,
    'deadlines' => $deadlines,
    'validated_requests' => $validated,
    'memory_growth_bytes' => $memoryGrowth,
    'peak_memory_bytes' => memory_get_peak_usage(true),
    'elapsed_seconds' => (hrtime(true) - $started) / 1_000_000_000,
];

fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);

if (
    $completedTasks !== CONCURRENT_REQUESTS
    || $validated < 2_000
    || $validated + $errors + $cancellations + $deadlines !== $index + CONCURRENT_REQUESTS
    || $cancellations < 1
    || $deadlines < 1
    || $memoryGrowth > MAX_MEMORY_GROWTH_BYTES
    || RunwireIntegration::runtime() !== null
) {
    throw new RuntimeException('Runwire persistent-worker soak did not satisfy release invariants.');
}
