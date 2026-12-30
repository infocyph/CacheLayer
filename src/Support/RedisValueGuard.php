<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Support;

use Infocyph\CacheLayer\Cache\Adapter\AdapterValueNormalizer;

/** @internal */
final class RedisValueGuard
{
    public const string DELETE_IF_UNCHANGED_SCRIPT = <<<'LUA'
local current = redis.call('GET', KEYS[1])
if current ~= ARGV[1] then
    return 0
end
for i = 2, #KEYS do
    if redis.call('GET', KEYS[i]) ~= ARGV[i] then
        return -1
    end
end
return redis.call('DEL', KEYS[1])
LUA;

    public const string FENCED_REPLACE_SCRIPT = <<<'LUA'
local current = redis.call('GET', KEYS[1])
if (ARGV[5] == 'absent' and current) or (ARGV[5] == 'present' and current ~= ARGV[1]) then
    return 0
end
for i = 2, #KEYS do
    local generation = redis.call('GET', KEYS[i])
    if not generation or string.lower(generation) ~= ARGV[i + 4] then
        return 0
    end
end
if tonumber(ARGV[3]) > 0 then
    redis.call('SET', KEYS[1], ARGV[2], ARGV[4], ARGV[3])
else
    redis.call('SET', KEYS[1], ARGV[2])
end
return 1
LUA;

    /** Unlike MGET, GET raises a server error when the key has the wrong Redis type. */
    public const string READ_STRING_BATCH_SCRIPT = <<<'LUA'
local values = {}
for i, key in ipairs(KEYS) do
    values[i] = redis.call('GET', key)
end
return values
LUA;

    private const string REPLACE_IF_UNCHANGED_SCRIPT = <<<'LUA'
local current = redis.call('GET', KEYS[1])
if not current then
    return false
end
if current == ARGV[1] then
    redis.call('SET', KEYS[1], ARGV[2])
    return ARGV[2]
end
return current
LUA;

    /** @var array<string, string> */
    private static array $scriptHashes = [];

    /** @throws \RuntimeException */
    public static function assertClusterDriver(): void
    {
        $version = phpversion('redis');
        if ($version === false || version_compare($version, '6.3.0', '<')) {
            throw new \RuntimeException('Native Redis Cluster requires phpredis 6.3.0 or newer for failover.');
        }
    }

    /** @throws \RuntimeException */
    public static function assertImmediateCommands(\Redis|\RedisCluster $client): void
    {
        if ($client->getMode() !== \Redis::ATOMIC) {
            throw new \RuntimeException('Redis cache coordination requires immediate commands.');
        }
    }

    /** @throws \RuntimeException */
    public static function conditionalDeletionResult(mixed $result): ?bool
    {
        return $result === -1 ? null : self::conditionalResult($result);
    }

    /** @throws \RuntimeException */
    public static function conditionalResult(mixed $result): bool
    {
        if ($result !== 0 && $result !== 1) {
            throw new \RuntimeException('Redis atomic script failed or has an unknown outcome.');
        }

        return $result === 1;
    }

    /** @throws \RuntimeException */
    public static function deleteIfUnchanged(\Redis $client, string $key, string $observed, bool $cached = false): bool
    {
        return self::evaluateScript($client, self::DELETE_IF_UNCHANGED_SCRIPT, [$key, $observed], 1, $cached) === 1;
    }

    /**
     * @param list<string> $arguments
     * @throws \RuntimeException
     */
    public static function evaluateScript(\Redis|\RedisCluster $client, string $script, array $arguments, int $numKeys, bool $cached): mixed
    {
        self::assertImmediateCommands($client);
        if (!$cached || !in_array($client::class, [\Redis::class, \RedisCluster::class], true)
            || ($client instanceof \RedisCluster && $numKeys === 0)) {
            return $client->eval($script, $arguments, $numKeys);
        }

        $hash = self::scriptHash($client, $script, $arguments[0] ?? '');
        $client->clearLastError();

        try {
            $result = self::cachedScriptResult($client->evalSha($hash, $arguments, $numKeys));
        } catch (\RedisException|\RedisClusterException $failure) {
            if (!str_starts_with($failure->getMessage(), 'NOSCRIPT ')) {
                throw $failure;
            }

            $client->clearLastError();

            return $client->eval($script, $arguments, $numKeys);
        }

        if ($result === false && str_starts_with($client->getLastError() ?? '', 'NOSCRIPT ')) {
            $client->clearLastError();

            return $client->eval($script, $arguments, $numKeys);
        }

        return $result;
    }

    /**
     * @param array<string, string> $generations
     * @return list<string>
     */
    public static function fencedReplaceArguments(string $key, ?string $observed, string $replacement, int $ttl, string $unit, array $generations): array
    {
        return [$key, ...array_keys($generations), $observed ?? '', $replacement, (string) $ttl, $unit,
            $observed === null ? 'absent' : 'present', ...array_values($generations)];
    }

    /** @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException */
    public static function leaseMilliseconds(float $seconds): int
    {
        $milliseconds = ceil($seconds * 1_000.0);
        if ($milliseconds > (float) (PHP_INT_MAX >> 1)) {
            throw new \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException('The Redis resolver lease exceeds the supported duration.');
        }

        return (int) $milliseconds;
    }

    /** @throws \RuntimeException */
    public static function read(\Redis|\RedisCluster $client, string $key): ?string
    {
        self::assertImmediateCommands($client);
        $client->clearLastError();
        $value = AdapterValueNormalizer::nullableString($client->get($key));
        if ($value === null && $client->getLastError() !== null) {
            throw new \RuntimeException('Redis read failed.');
        }

        return $value;
    }

    /** @throws \RuntimeException */
    public static function replaceIfUnchanged(
        \Redis $client,
        string $key,
        string $observed,
        string $replacement,
        bool $cached = false,
    ): string|false {
        return AdapterValueNormalizer::nullableString(self::evaluateScript(
            $client,
            self::REPLACE_IF_UNCHANGED_SCRIPT,
            [$key, $observed, $replacement],
            1,
            $cached,
        )) ?? false;
    }

    /**
     * @param array<array-key, mixed> $options
     * @throws \RuntimeException
     */
    public static function setNx(\Redis $client, string $key, string $blob, array $options): bool
    {
        self::assertImmediateCommands($client);
        $client->clearLastError();
        $stored = $client->set($key, $blob, $options);
        if ($stored === true) {
            return true;
        }
        if ($client->getLastError() !== null) {
            throw new \RuntimeException('Redis conditional set failed or has an unknown outcome.');
        }

        return false;
    }

    public static function usesImmediateRawCommands(\Redis|\RedisCluster $client): bool
    {
        return $client->getMode() === \Redis::ATOMIC
            && $client->getOption(\Redis::OPT_SERIALIZER) === \Redis::SERIALIZER_NONE
            && $client->getOption(\Redis::OPT_COMPRESSION) === \Redis::COMPRESSION_NONE
            && in_array($client->getOption(\Redis::OPT_PREFIX), ['', null], true);
    }

    /**
     * @return array<mixed>|int|string|false|null
     * @throws \RuntimeException
     */
    private static function cachedScriptResult(mixed $result): array|int|string|false|null
    {
        if (is_array($result) || is_int($result) || is_string($result) || $result === false || $result === null) {
            return $result;
        }

        throw new \RuntimeException('Redis cached script returned an unexpected result.');
    }

    /** @throws \RuntimeException */
    private static function scriptHash(\Redis|\RedisCluster $client, string $script, string $key): string
    {
        if (isset(self::$scriptHashes[$script])) {
            return self::$scriptHashes[$script];
        }

        $hash = AdapterValueNormalizer::nullableString($client instanceof \RedisCluster
            ? $client->script($key, 'LOAD', $script)
            : $client->script('LOAD', $script));
        if ($hash === null || preg_match('/^[a-f0-9]{40}$/D', $hash) !== 1) {
            throw new \RuntimeException('Redis did not return a valid script identifier.');
        }
        if (count(self::$scriptHashes) < 16 && strlen($script) <= 4_096) {
            self::$scriptHashes[$script] = $hash;
        }

        return $hash;
    }
}
