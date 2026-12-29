<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Support;

use InvalidArgumentException;
use ReflectionReference;

final class BoundedValueTraversal
{
    public const int MAX_DEPTH = 128;

    private const int MAX_NODES = 65_536;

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
