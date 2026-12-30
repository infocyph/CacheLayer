<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Support;

use InvalidArgumentException;
use ReflectionReference;

final class BoundedValueTraversal
{
    public const int MAX_DEPTH = 128;

    private const int MAX_NODES = 65_536;

    public static function accountedBytes(mixed $value, int $limit): ?int
    {
        $remaining = $limit;
        $nodes = 0;

        return self::charge($value, 0, $remaining, $nodes) ? $limit - $remaining : null;
    }

    /**
     * @param (callable(mixed): void)|null $validateLeaf
     * @throws InvalidArgumentException
     */
    public static function assertSafe(mixed $value, ?callable $validateLeaf = null): void
    {
        $nodes = 0;
        self::visit($value, 0, [], $nodes, $validateLeaf);
    }

    /**
     * @param array<mixed> $value
     * @throws InvalidArgumentException
     */
    private static function assertDepth(int $depth, array $value): void
    {
        if ($depth >= self::MAX_DEPTH && $value !== []) {
            throw new InvalidArgumentException('The value graph exceeds the supported nesting depth.');
        }
    }

    /** @throws InvalidArgumentException */
    private static function assertNodeBudget(int $nodes): void
    {
        if ($nodes > self::MAX_NODES) {
            throw new InvalidArgumentException('The value graph exceeds the supported traversal budget.');
        }
    }

    private static function charge(mixed $value, int $depth, int &$remaining, int &$nodes): bool
    {
        $bytes = match (true) {
            is_string($value) => max(1, strlen($value)),
            is_int($value), is_float($value) => 8,
            $value === null, is_bool($value), is_array($value) => 1,
            default => null,
        };
        if ($bytes === null || $bytes > $remaining || $depth > self::MAX_DEPTH || ++$nodes > self::MAX_NODES) {
            return false;
        }
        $remaining -= $bytes;

        return !is_array($value) || self::chargeArray($value, $depth, $remaining, $nodes);
    }

    /** @param array<mixed> $values */
    private static function chargeArray(array $values, int $depth, int &$remaining, int &$nodes): bool
    {
        return array_all($values, static function (mixed $value, int|string $key) use ($values, $depth, &$remaining, &$nodes): bool {
            $keyBytes = is_int($key) ? 8 : max(1, strlen($key));
            if ($keyBytes > $remaining || ReflectionReference::fromArrayElement($values, $key) !== null) {
                return false;
            }
            $remaining -= $keyBytes;

            return self::charge($value, $depth + 1, $remaining, $nodes);
        });
    }

    /**
     * @param array<mixed> $current
     * @param array<string,true> $references
     * @return array<string,true>
     * @throws InvalidArgumentException
     */
    private static function childReferences(array $current, int|string $key, array $references): array
    {
        $reference = ReflectionReference::fromArrayElement($current, $key);
        if (!$reference instanceof ReflectionReference) {
            return $references;
        }

        $id = bin2hex($reference->getId());
        if (isset($references[$id])) {
            throw new InvalidArgumentException('Recursive array references are not supported.');
        }
        $references[$id] = true;

        return $references;
    }

    /**
     * @param array<string,true> $references
     * @param (callable(mixed): void)|null $validateLeaf
     * @throws InvalidArgumentException
     */
    private static function visit(
        mixed $value,
        int $depth,
        array $references,
        int &$nodes,
        ?callable $validateLeaf,
    ): void {
        self::assertNodeBudget(++$nodes);
        if (!is_array($value)) {
            if ($validateLeaf !== null) {
                $validateLeaf($value);
            }

            return;
        }

        self::assertDepth($depth, $value);
        foreach ($value as $key => $item) {
            self::visit(
                $item,
                $depth + 1,
                self::childReferences($value, $key, $references),
                $nodes,
                $validateLeaf,
            );
        }
    }
}
