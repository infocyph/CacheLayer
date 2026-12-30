<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Memoize;

use Closure;
use Infocyph\CacheLayer\Support\BoundedValueTraversal;
use WeakMap;

/** @internal */
final class CallableFingerprint
{
    private static int $nextObjectId = 0;

    /** @var WeakMap<object, string>|null */
    private static ?WeakMap $objects = null;

    /** @throws \LogicException */
    public static function callable(callable $callable): string
    {
        if ($callable instanceof Closure) {
            return 'closure:' . self::objectIdentity($callable);
        }
        if (is_object($callable)) {
            return 'invokable:' . self::objectIdentity($callable);
        }
        if (is_string($callable)) {
            return 'string:' . $callable;
        }

        return self::methodFingerprint($callable);
    }

    public static function flush(): void
    {
        self::$objects = new WeakMap();
    }

    public static function objectIdentity(object $object): string
    {
        self::$objects ??= new WeakMap();

        return self::$objects[$object] ??= $object::class . '#' . ++self::$nextObjectId;
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function value(mixed $value): mixed
    {
        BoundedValueTraversal::assertSafe($value);

        return self::normalizeValue($value);
    }

    /**
     * @throws \LogicException
     */
    private static function methodFingerprint(mixed $method): string
    {
        if (!is_array($method) || !isset($method[0], $method[1])
            || (!is_object($method[0]) && !is_string($method[0])) || !is_string($method[1])) {
            throw new \LogicException('Invalid callable method representation.');
        }

        $target = is_object($method[0])
            ? self::objectIdentity($method[0])
            : 'class:' . $method[0];

        return 'array:' . $target . '::' . $method[1];
    }

    private static function normalizeValue(mixed $value): mixed
    {
        return match (true) {
            $value === null => ['null'],
            is_bool($value) => ['bool', $value],
            is_int($value) => ['int', $value],
            is_float($value) => ['float', serialize($value)],
            is_string($value) => ['string', $value],
            $value instanceof Closure => ['closure', self::objectIdentity($value)],
            is_object($value) => ['object', self::objectIdentity($value)],
            is_resource($value) => ['resource', get_resource_type($value), (int) $value],
            is_array($value) => ['array', self::values($value)],
            default => ['type', get_debug_type($value)],
        };
    }

    /**
     * @param array<mixed> $values
     * @return list<array{key:array{0:string,1:int|string},value:mixed}>
     */
    private static function values(array $values): array
    {
        $normalized = [];
        foreach ($values as $key => $value) {
            $normalized[] = [
                'key' => [is_int($key) ? 'int' : 'string', $key],
                'value' => self::normalizeValue($value),
            ];
        }

        return $normalized;
    }
}
