<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Lock;

use Infocyph\CacheLayer\Support\RedisValueGuard;
use RuntimeException;

final readonly class RedisLockProvider implements LockProviderInterface
{
    use GeneratesLockTokens;
    use PollingLockProviderHelpers;

    private int $retrySleepMicros;

    /**
     * @throws RuntimeException
     */
    public function __construct(
        private \Redis $redis,
        private string $prefix = 'cachelayer:lock:',
        int $retrySleepMicros = 50_000,
    ) {
        $this->assertRedisExtensionLoaded();
        $this->retrySleepMicros = self::normalizeRetrySleepMicros($retrySleepMicros);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws RuntimeException
     * @phpstan-impure
     */
    #[\Override]
    public function acquire(string $key, float $waitSeconds, float $leaseSeconds = 30.0): ?LockHandle
    {
        $ttlMs = self::leaseMilliseconds($leaseSeconds);
        RedisValueGuard::assertImmediateCommands($this->redis);

        return $this->acquireWithRetry(
            $this->prefix,
            $key,
            $waitSeconds,
            $leaseSeconds,
            fn(string $lockKey, string $token): bool => RedisValueGuard::setNx($this->redis, $lockKey, $token, ['nx', 'px' => $ttlMs]),
        );
    }

    /**
     * @throws \InvalidArgumentException
     * @throws RuntimeException
     * @phpstan-impure
     */
    #[\Override]
    public function refresh(?LockHandle $handle, float $leaseSeconds): bool
    {
        if (!$handle instanceof LockHandle) {
            return false;
        }

        $ttlMs = self::leaseMilliseconds($leaseSeconds);
        $script = <<<'LUA'
if redis.call("GET", KEYS[1]) == ARGV[1] then
    return redis.call("PEXPIRE", KEYS[1], ARGV[2])
end
return 0
LUA;

        return RedisValueGuard::conditionalResult(RedisValueGuard::evaluateScript(
            $this->redis,
            $script,
            [$handle->key, $handle->token, (string) $ttlMs],
            1,
            false,
        ));
    }

    #[\Override]
    public function release(?LockHandle $handle): void
    {
        $script = <<<'LUA'
if redis.call("GET", KEYS[1]) == ARGV[1] then
    return redis.call("DEL", KEYS[1])
end
return 0
LUA;

        $this->releaseWithGuard(
            $handle,
            function (LockHandle $lock) use ($script): void {
                RedisValueGuard::evaluateScript($this->redis, $script, [$lock->key, $lock->token], 1, false);
            },
        );
    }

    /**
     * @throws RuntimeException
     */
    private function assertRedisExtensionLoaded(): void
    {
        if (!class_exists(\Redis::class)) {
            throw new RuntimeException('phpredis extension not loaded');
        }
    }
}
