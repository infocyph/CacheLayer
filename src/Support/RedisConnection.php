<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Support;

use Infocyph\CacheLayer\Cache\Adapter\AdapterValueNormalizer;
use InvalidArgumentException;
use RuntimeException;
use ValueError;

final class RedisConnection
{
    private const float CONNECT_TIMEOUT_SECONDS = 1.0;

    private const float READ_TIMEOUT_SECONDS = 1.0;

    /**
     * @throws RuntimeException
     * @throws InvalidArgumentException
     */
    public static function connect(#[\SensitiveParameter] string $dsn): \Redis
    {
        [$host, $port, $database, $credentials] = self::parseDsn($dsn);
        $connection = new \Redis();
        if (!$connection->connect(
            $host,
            $port,
            self::CONNECT_TIMEOUT_SECONDS,
            null,
            0,
            self::READ_TIMEOUT_SECONDS,
        )) {
            throw new RuntimeException('Unable to connect to the Redis-compatible server.');
        }
        self::authenticate($connection, $credentials);
        if ($database !== null && !$connection->select($database)) {
            throw new RuntimeException('Unable to select the Redis-compatible database.');
        }

        return $connection;
    }

    /**
     * @internal
     * @param non-empty-list<array{string, int, string}> $records
     * @throws InvalidArgumentException
     */
    public static function writeExpiring(\Redis $connection, array $records, ?int $chunkSize): bool
    {
        $count = count($records);
        if ($chunkSize === null || $count <= $chunkSize) {
            return self::writePipeline($connection, $records);
        }
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('The Redis pipeline chunk size must be positive.');
        }
        for ($offset = 0; $offset < $count; $offset += $chunkSize) {
            if (!self::writePipeline($connection, array_slice($records, $offset, $chunkSize))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \Redis $connection The connected client.
     * @param string|array|null $credentials The optional Redis credentials.
     * @phpstan-param string|array{string, string}|null $credentials
     * @throws RuntimeException
     */
    private static function authenticate(\Redis $connection, #[\SensitiveParameter] string|array|null $credentials): void
    {
        if ($credentials !== null && !$connection->auth($credentials)) {
            throw new RuntimeException('Redis-compatible server authentication failed.');
        }
    }

    /**
     * @param array $parts The parsed DSN parts.
     * @phpstan-param array<string, int|string> $parts
     * @phpstan-return string|array{string, string}|null
     * @throws InvalidArgumentException
     */
    private static function parseCredentials(#[\SensitiveParameter] array $parts): string|array|null
    {
        $pass = $parts['pass'] ?? null;
        if (!is_string($pass) || $pass === '') {
            if (isset($parts['user']) || isset($parts['pass'])) {
                throw new InvalidArgumentException('Invalid Redis-compatible DSN.');
            }

            return null;
        }

        $password = rawurldecode($pass);
        $user = $parts['user'] ?? null;
        if (!is_string($user) || $user === '') {
            return $password;
        }

        return [rawurldecode($user), $password];
    }

    /**
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    private static function parseDatabaseId(string $path): ?int
    {
        if ($path === '' || $path === '/') {
            return null;
        }
        if (!extension_loaded('filter')) {
            throw new RuntimeException('The filter extension is required to select a Redis-compatible database by DSN.');
        }

        $databaseId = filter_var(ltrim($path, '/'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($databaseId === false) {
            throw new InvalidArgumentException('Invalid Redis-compatible DSN.');
        }

        return $databaseId;
    }

    /**
     * @param string $dsn The Redis-compatible DSN.
     * @phpstan-return array{string, int, int|null, string|array{string, string}|null}
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    private static function parseDsn(#[\SensitiveParameter] string $dsn): array
    {
        $parts = self::parseDsnParts($dsn);
        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        if (
            !is_string($scheme)
            || !in_array($scheme, ['redis', 'valkey'], true)
            || !is_string($host)
            || $host === ''
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException('Invalid Redis-compatible DSN.');
        }

        $path = $parts['path'] ?? '';
        if (!is_string($path)) {
            throw new InvalidArgumentException('Invalid Redis-compatible DSN.');
        }
        $databaseId = self::parseDatabaseId($path);

        $port = $parts['port'] ?? 6379;
        if (!is_int($port) || $port < 1 || $port > 65_535) {
            throw new InvalidArgumentException('Invalid Redis-compatible DSN.');
        }

        return [$host, $port, $databaseId, self::parseCredentials($parts)];
    }

    /**
     * @param string $dsn The Redis-compatible DSN.
     * @phpstan-return array<string, int|string>
     * @throws InvalidArgumentException
     */
    private static function parseDsnParts(#[\SensitiveParameter] string $dsn): array
    {
        try {
            $parts = parse_url($dsn);
        } catch (ValueError) {
            throw new InvalidArgumentException('Invalid Redis-compatible DSN.');
        }

        if (!is_array($parts)) {
            throw new InvalidArgumentException('Invalid Redis-compatible DSN.');
        }

        return $parts;
    }

    /** @param list<array{string, int, string}> $records */
    private static function writePipeline(\Redis $connection, array $records): bool
    {
        $pipeline = AdapterValueNormalizer::redisPipeline($connection->multi(\Redis::PIPELINE));
        if ($pipeline === null) {
            return false;
        }
        foreach ($records as [$key, $ttl, $blob]) {
            $pipeline->setex($key, $ttl, $blob);
        }
        $results = $pipeline->exec();

        return AdapterValueNormalizer::completeWriteBatch($results, count($records));
    }
}
