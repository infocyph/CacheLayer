<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Lock;

use Throwable;

trait PollingLockProviderHelpers
{
    /**
     * @throws \InvalidArgumentException
     */
    protected static function leaseMilliseconds(float $leaseSeconds): int
    {
        if (!is_finite($leaseSeconds) || $leaseSeconds <= 0.0) {
            throw new \InvalidArgumentException('Lock lease duration must be finite and positive.');
        }

        $milliseconds = ceil($leaseSeconds * 1000.0);
        if ($milliseconds >= (float) PHP_INT_MAX) {
            throw new \InvalidArgumentException('Lock lease duration exceeds the supported range.');
        }

        return max(1, (int) $milliseconds);
    }

    /**
     * @throws \InvalidArgumentException
     */
    protected static function leaseSeconds(float $leaseSeconds): int
    {
        if (!is_finite($leaseSeconds) || $leaseSeconds <= 0.0) {
            throw new \InvalidArgumentException('Lock lease duration must be finite and positive.');
        }

        $seconds = ceil($leaseSeconds);
        if ($seconds >= (float) PHP_INT_MAX) {
            throw new \InvalidArgumentException('Lock lease duration exceeds the supported range.');
        }

        return max(1, (int) $seconds);
    }

    protected static function normalizeRetrySleepMicros(int $retrySleepMicros): int
    {
        return max(1_000, $retrySleepMicros);
    }

    /** @throws \InvalidArgumentException */
    protected static function retryDeadline(float $waitSeconds): float
    {
        if (!is_finite($waitSeconds)) {
            throw new \InvalidArgumentException('Lock wait duration must be finite.');
        }

        return (float) hrtime(true) / 1_000_000_000.0 + max(0.0, $waitSeconds);
    }

    /**
     * @param string $prefix The prefix argument.
     * @param string $key The key argument.
     * @param float $waitSeconds The wait seconds argument.
     * @param float $leaseSeconds The lease seconds argument.
     * @param callable $attemptAcquire The attempt acquire argument.
     * @phpstan-param callable(string,string):bool $attemptAcquire
     * @throws \InvalidArgumentException
     */
    protected function acquireWithRetry(
        string $prefix,
        string $key,
        float $waitSeconds,
        float $leaseSeconds,
        callable $attemptAcquire,
    ): ?LockHandle {
        if (!is_finite($leaseSeconds) || $leaseSeconds <= 0.0) {
            throw new \InvalidArgumentException('Lock lease duration must be finite and positive.');
        }

        $deadline = self::retryDeadline($waitSeconds);
        $lockKey = $prefix . self::digestLockKey($key);
        $token = self::generateToken();
        if ($token === null) {
            return null;
        }

        do {
            if ($attemptAcquire($lockKey, $token)) {
                return new LockHandle($lockKey, $token, leaseSeconds: $leaseSeconds);
            }
        } while ($this->waitForRetry($deadline));

        return null;
    }

    /**
     * @param LockHandle|null $handle The handle argument.
     * @param callable $releaser The releaser argument.
     * @phpstan-param callable(LockHandle):void $releaser
     */
    protected function releaseWithGuard(?LockHandle $handle, callable $releaser): void
    {
        if (!$handle instanceof LockHandle) {
            return;
        }

        try {
            $releaser($handle);
        } catch (Throwable) {
            // Best effort unlock.
        }
    }

    protected function waitForRetry(float $deadline): bool
    {
        $remaining = $deadline - (float) hrtime(true) / 1_000_000_000.0;
        if ($remaining <= 0.0) {
            return false;
        }

        usleep((int) min($this->retrySleepMicros, ceil($remaining * 1_000_000.0)));

        return (float) hrtime(true) / 1_000_000_000.0 < $deadline;
    }
}
