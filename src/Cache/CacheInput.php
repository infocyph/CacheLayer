<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;

/** @internal */
final class CacheInput
{
    /**
     * @template K
     * @template V
     * @param iterable<K, V> $entries
     * @return iterable<K, V>
     * @throws CacheInvalidArgumentException
     */
    public static function boundedBatch(iterable $entries, ?int $maximum): iterable
    {
        if ($maximum === null) {
            return $entries;
        }
        if (is_array($entries)) {
            self::limitKeys($entries, $maximum);

            return $entries;
        }

        return (static function () use ($entries, $maximum): \Generator {
            $count = 0;
            foreach ($entries as $key => $entry) {
                if (++$count > $maximum) {
                    throw new CacheInvalidArgumentException("A batch supports at most {$maximum} keys.");
                }

                yield $key => $entry;
            }
        })();
    }

    public static function bucket(string $key, int $bucketCount): int
    {
        return hexdec(substr(hash('xxh3', $key), 0, 8)) % $bucketCount;
    }

    /** @throws CacheInvalidArgumentException */
    public static function expiryTimestamp(int $ttl, int $now): int
    {
        if (($now > 0 && $ttl > PHP_INT_MAX - $now)
            || ($now < 0 && $ttl < PHP_INT_MIN - $now)) {
            throw new CacheInvalidArgumentException('TTL is outside the supported timestamp range.');
        }

        return $now + $ttl;
    }

    /**
     * @param list<string> $keys
     * @return array<int, list<string>>
     */
    public static function groupByBucket(array $keys, int $bucketCount): array
    {
        $groups = [];
        foreach ($keys as $key) {
            $groups[self::bucket($key, $bucketCount)][] = $key;
        }

        return $groups;
    }

    public static function jitteredTtl(?int $ttl, ?int $percent): ?int
    {
        if ($ttl === null || $ttl <= 1 || $percent === 0) {
            return $ttl;
        }

        $rate = $percent ?? 8;
        $maximum = intdiv($ttl, 100) * $rate + intdiv(($ttl % 100) * $rate, 100);
        $maximum = min($ttl - 1, max($percent === null ? 1 : 0, $maximum));

        return $maximum === 0 ? $ttl : $ttl - random_int(0, $maximum);
    }

    /** @throws CacheInvalidArgumentException */
    public static function key(string $key): void
    {
        if (strlen($key) < 1 || strlen($key) > 64 || preg_match('/^[A-Za-z0-9_.-]+$/D', $key) !== 1) {
            throw new CacheInvalidArgumentException(
                'Cache keys must contain 1-64 characters from A-Z, a-z, 0-9, _, ., and -.',
            );
        }
    }

    /**
     * @param array<array-key, mixed> $keys
     * @return list<string>
     * @throws CacheInvalidArgumentException
     */
    public static function keys(array $keys, ?int $maximum = null): array
    {
        if ($maximum !== null) {
            self::limitKeys($keys, $maximum);
        }
        $validated = [];
        foreach ($keys as $key) {
            if (!is_string($key)) {
                throw new CacheInvalidArgumentException('Cache keys must be strings.');
            }
            self::key($key);
            $validated[] = $key;
        }

        return $validated;
    }

    /**
     * @param array<array-key, mixed> $keys
     * @throws CacheInvalidArgumentException
     */
    public static function limitKeys(array $keys, int $maximum): void
    {
        if (count($keys) > $maximum) {
            throw new CacheInvalidArgumentException("A batch supports at most {$maximum} keys.");
        }
    }

    /**
     * Collect string keys for the facade's bulk validation.
     *
     * @param iterable<mixed> $keys
     * @return list<string>
     * @throws CacheInvalidArgumentException
     */
    public static function materializeKeys(iterable $keys): array
    {
        $materialized = [];
        foreach ($keys as $key) {
            if (!is_string($key)) {
                throw new CacheInvalidArgumentException('Cache keys must be strings.');
            }
            $materialized[] = $key;
        }

        return $materialized;
    }

    /** @throws CacheInvalidArgumentException */
    public static function namespace(string $namespace): string
    {
        if (strlen($namespace) < 1
            || strlen($namespace) > 64
            || preg_match('/^[A-Za-z0-9_.-]+$/D', $namespace) !== 1) {
            throw new CacheInvalidArgumentException(
                'Cache namespaces must contain 1-64 characters from A-Z, a-z, 0-9, _, ., and -.',
            );
        }

        return $namespace;
    }

    /** @throws CacheInvalidArgumentException */
    public static function relativeTtl(int $expiresAt, int $now): int
    {
        if ($now > 0 && $expiresAt < PHP_INT_MIN + $now) {
            // The exact negative duration is unrepresentable, but the item is already expired.
            return PHP_INT_MIN;
        }
        if ($now < 0 && $expiresAt > PHP_INT_MAX + $now) {
            throw new CacheInvalidArgumentException('TTL is outside the supported timestamp range.');
        }

        return $expiresAt - $now;
    }

    /**
     * @param array<array-key, mixed> $tags
     * @return list<string>
     * @throws CacheInvalidArgumentException
     */
    public static function tags(array $tags): array
    {
        $validated = [];
        $seen = [];
        foreach ($tags as $tag) {
            if (!is_string($tag)
                || strlen($tag) < 1
                || strlen($tag) > 64
                || preg_match('/^[A-Za-z0-9_.-]+$/D', $tag) !== 1) {
                throw new CacheInvalidArgumentException(
                    'Cache tags must contain 1-64 characters from A-Z, a-z, 0-9, _, ., and -.',
                );
            }
            if (!isset($seen[$tag])) {
                $seen[$tag] = true;
                $validated[] = $tag;
            }
        }

        return $validated;
    }

    /** @throws CacheInvalidArgumentException */
    public static function ttl(mixed $ttl): ?int
    {
        if ($ttl === null) {
            return null;
        }
        if (is_int($ttl)) {
            if ($ttl > 0 && $ttl > PHP_INT_MAX - time()) {
                throw new CacheInvalidArgumentException('TTL is outside the supported timestamp range.');
            }

            return $ttl;
        }
        if ($ttl instanceof DateInterval) {
            $now = new DateTimeImmutable();

            return self::relativeTtl($now->add($ttl)->getTimestamp(), $now->getTimestamp());
        }
        if ($ttl instanceof DateTimeInterface) {
            return self::relativeTtl($ttl->getTimestamp(), time());
        }

        throw new CacheInvalidArgumentException(
            'TTL must be null, an integer, DateInterval, or DateTimeInterface.',
        );
    }

    /**
     * @param array<array-key, mixed> $caps
     * @return array<int, int>
     * @throws CacheInvalidArgumentException
     */
    public static function upperTierTtlCaps(array $caps, int $tiers): array
    {
        $valid = [];
        foreach ($caps as $index => $ttl) {
            if (!is_int($index) || $index < 0 || $index >= $tiers
                || ($ttl !== null && (!is_int($ttl) || $ttl < 1))) {
                throw new CacheInvalidArgumentException('A tier TTL must be null or positive and assigned to an upper tier.');
            }
            if ($ttl !== null) {
                self::expiryTimestamp($ttl, time());
                $valid[$index] = $ttl;
            }
        }

        return $valid;
    }
}
