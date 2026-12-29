<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache;

use Infocyph\CacheLayer\Exceptions\CacheBackendException;
use Throwable;

/** @internal Shared facade policy for backend outcomes and duration metrics. */
trait CacheBackendOperations
{
    /**
     * @template T
     * @param callable(): T $operation
     * @param T $fallback
     * @return T
     * @throws CacheBackendException
     */
    private function backend(callable $operation, mixed $fallback, string $name): mixed
    {
        try {
            return $this->options->detailedMetrics && $this->metrics !== null
                ? $this->timeBackendCall($operation, $name)
                : $operation();
        } catch (Throwable $failure) {
            $this->reportBackendFailure($failure);

            return $fallback;
        }
    }

    private function metric(string $name, int $amount = 1): void
    {
        if ($amount > 0) {
            $this->metrics?->increment($this->adapter::class, $name, $amount);
        }
    }

    private function metricDuration(string $name, int|float $elapsedNanoseconds): void
    {
        $this->metric($name . '_timed');
        $this->metric($name . '_microseconds', (int) ((float) $elapsedNanoseconds / 1_000.0));
    }

    /** @throws CacheBackendException */
    private function reportBackendFailure(Throwable $failure): void
    {
        $this->metric('backend_failure');
        if (!$this->options->failOpen) {
            throw $failure instanceof CacheBackendException
                ? $failure
                : new CacheBackendException('Cache backend operation failed.', 0, $failure);
        }
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function timeBackendCall(callable $operation, string $name): mixed
    {
        $started = hrtime(true);

        try {
            return $operation();
        } finally {
            $this->metricDuration($name, hrtime(true) - $started);
        }
    }
}
