<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache;

use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Psr\Cache\CacheItemInterface;

/** @internal */
final class CacheBatchResults
{
    /**
     * @param array<int|string, CacheItemInterface> $items
     * @return array<int|string, string>
     */
    public static function collectTagSnapshots(array $items): array
    {
        $tags = [];
        foreach ($items as $item) {
            if ($item instanceof CacheItem && $item->isHit()) {
                $tags += $item->getTagGenerations();
            }
        }

        return $tags;
    }

    /**
     * @param list<string> $keys
     * @param array<int|string, CacheItemInterface> $items
     * @return iterable<string, CacheItemInterface>
     */
    public static function items(array $keys, array $items): iterable
    {
        if (!self::requiresKeyPreservation($keys)) {
            // The key-preservation check excludes integer-coercible logical keys.
            /** @var array<string, CacheItemInterface> $items */
            return $items;
        }

        return (static function () use ($keys, $items): \Generator {
            foreach ($keys as $key) {
                yield $key => $items[$key];
            }
        })();
    }

    /**
     * @param array<int|string, CacheItemInterface> $items
     * @param array<int|string, string> $generations
     * @param callable(string): CacheItemInterface $miss
     * @return array<int|string, CacheItemInterface>
     */
    public static function rejectStale(array $items, array $generations, callable $miss): array
    {
        foreach ($items as $key => $item) {
            if ($item instanceof CacheItem && $item->isHit()
                && !self::tagSnapshotMatches($item->getTagGenerations(), $generations)) {
                $items[$key] = $miss((string) $key);
            }
        }

        return $items;
    }

    /**
     * @param array<int|string, string> $snapshot
     * @param array<int|string, string> $generations
     */
    public static function tagSnapshotMatches(array $snapshot, array $generations): bool
    {
        foreach ($snapshot as $tag => $expected) {
            $current = $generations[$tag] ?? null;
            if (!is_string($current) || !hash_equals($expected, $current)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $keys
     * @param iterable<string, CacheItemInterface> $items
     * @return iterable<string, mixed>
     */
    public static function values(array $keys, iterable $items, mixed $default): iterable
    {
        $byIdentity = [];
        foreach ($items as $item) {
            $byIdentity["key:\0" . $item->getKey()] = $item;
        }

        if (!self::requiresKeyPreservation($keys)) {
            $values = [];
            foreach ($keys as $key) {
                $item = $byIdentity["key:\0" . $key];
                $values[$key] = $item->isHit() ? $item->get() : $default;
            }

            return $values;
        }

        return (static function () use ($keys, $byIdentity, $default): \Generator {
            foreach ($keys as $key) {
                $item = $byIdentity["key:\0" . $key];

                yield $key => $item->isHit() ? $item->get() : $default;
            }
        })();
    }

    /** @param list<string> $keys */
    private static function requiresKeyPreservation(array $keys): bool
    {
        return array_any(
            $keys,
            static function (string $key): bool {
                $probe = [$key => true];

                return array_key_first($probe) !== $key;
            },
        );
    }
}
