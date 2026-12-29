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
    public static function evaluateScript(\Redis $client, string $script, array $arguments, int $numKeys, bool $cached): mixed
    {
        if (!$cached || $client::class !== \Redis::class) {
            return $client->eval($script, $arguments, $numKeys);
        }

        $hash = self::scriptHash($client, $script);
        $client->clearLastError();

        try {
            $result = self::cachedScriptResult($client->evalSha($hash, $arguments, $numKeys));
        } catch (\RedisException $failure) {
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
    private static function scriptHash(\Redis $client, string $script): string
    {
        if (isset(self::$scriptHashes[$script])) {
            return self::$scriptHashes[$script];
        }

        $hash = AdapterValueNormalizer::nullableString($client->script('LOAD', $script));
        if ($hash === null || preg_match('/^[a-f0-9]{40}$/D', $hash) !== 1) {
            throw new \RuntimeException('Redis did not return a valid script identifier.');
        }
        if (count(self::$scriptHashes) < 16 && strlen($script) <= 4_096) {
            self::$scriptHashes[$script] = $hash;
        }

        return $hash;
    }
}
