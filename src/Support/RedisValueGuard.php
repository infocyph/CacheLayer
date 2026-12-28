<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Support;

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

    public static function deleteIfUnchanged(\Redis $client, string $key, string $observed): bool
    {
        return $client->eval(self::DELETE_IF_UNCHANGED_SCRIPT, [$key, $observed], 1) === 1;
    }

    /** @throws \RuntimeException */
    public static function read(\Redis $client, string $key): mixed
    {
        $client->clearLastError();
        $value = $client->get($key);
        if ($value === false && $client->getLastError() !== null) {
            throw new \RuntimeException('Redis atomic read failed.');
        }

        return $value;
    }

    public static function replaceIfUnchanged(
        \Redis $client,
        string $key,
        string $observed,
        string $replacement,
    ): string|false {
        $result = $client->eval(
            self::REPLACE_IF_UNCHANGED_SCRIPT,
            [$key, $observed, $replacement],
            1,
        );

        return is_string($result) ? $result : false;
    }

    /**
     * @param array<array-key, mixed> $options
     * @throws \RuntimeException
     */
    public static function setNx(\Redis $client, string $key, string $blob, array $options): bool
    {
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
}
