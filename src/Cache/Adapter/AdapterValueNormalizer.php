<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use MongoDB\Collection;

final class AdapterValueNormalizer
{
    /** @param array<mixed> $values */
    public static function allTrue(array $values): bool
    {
        return array_all($values, static fn(mixed $value): bool => $value === true);
    }

    public static function completeWriteBatch(mixed $values, int $expected): bool
    {
        return is_array($values) && count($values) === $expected && self::allTrue($values);
    }

    /**
     * @phpstan-return array<string, mixed>|null
     * @param mixed $value The value argument.
     */
    public static function fromArrayLikeOrToArray(mixed $value): ?array
    {
        return match (true) {
            $value === null => null,
            is_array($value) => self::normalizeAssoc($value),
            $value instanceof \ArrayAccess && $value instanceof \Traversable => self::normalizeAssoc(iterator_to_array($value)),
            is_object($value) => self::normalizeFromToArray($value),
            default => null,
        };
    }

    /**
     * @phpstan-return array<string, mixed>|null
     * @param mixed $value The value argument.
     */
    public static function fromJsonOrArrayLike(mixed $value): ?array
    {
        $arrayLike = self::fromArrayLikeOrToArray($value);
        if ($arrayLike !== null) {
            return $arrayLike;
        }
        if ($value instanceof \JsonSerializable) {
            $json = $value->jsonSerialize();

            return is_array($json) ? self::normalizeAssoc($json) : null;
        }

        return null;
    }

    public static function intOrZero(mixed $value): int
    {
        return match (true) {
            is_int($value) => $value,
            is_numeric($value) => (int) $value,
            default => 0,
        };
    }

    /** @throws \RuntimeException */
    public static function mongoWriteCount(mixed $result, string $method): int
    {
        if (!is_object($result) || !is_callable([$result, $method])) {
            throw new \RuntimeException('MongoDB atomic write returned no result.');
        }
        if (is_callable([$result, 'isAcknowledged']) && $result->isAcknowledged() !== true) {
            throw new \RuntimeException('MongoDB atomic write was not acknowledged.');
        }
        $count = $result->{$method}();
        if ($count !== 0 && $count !== 1) {
            throw new \RuntimeException('MongoDB atomic write returned an invalid count.');
        }

        return $count;
    }

    /**
     * @param array $value The value argument.
     * @phpstan-param array<mixed, mixed> $value
     * @phpstan-return array<string, mixed>
     */
    public static function normalizeAssoc(array $value): array
    {
        $out = [];
        foreach ($value as $k => $v) {
            if (is_string($k)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /** @return array<array-key, mixed>|null */
    public static function nullableArray(mixed $value): ?array
    {
        return is_array($value) ? $value : null;
    }

    public static function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    public static function pdoDriver(\PDO $connection): string
    {
        /** @var mixed $driver PDO subclasses may override getAttribute(). */
        $driver = $connection->getAttribute(\PDO::ATTR_DRIVER_NAME);

        return is_string($driver) ? $driver : '';
    }

    public static function pdoInteger(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    public static function pdoPayload(mixed $value, ?int $maxPayloadBytes = null): ?string
    {
        if (!is_resource($value)) {
            return is_string($value) ? $value : null;
        }
        if ($maxPayloadBytes === null || $maxPayloadBytes === PHP_INT_MAX) {
            $payload = stream_get_contents($value);

            return $payload === false ? null : $payload;
        }

        $remaining = $maxPayloadBytes + 1;
        $payload = '';
        $chunk = null;
        while ($remaining > 0 && $chunk !== '') {
            // A length-limited stream_get_contents can allocate the entire requested size up front.
            $chunk = fread($value, min(8_192, $remaining));
            if ($chunk === false) {
                return null;
            }
            $payload .= $chunk;
            $remaining -= strlen($chunk);
        }

        return $payload;
    }

    public static function redisPipeline(mixed $value): ?\Redis
    {
        return $value instanceof \Redis ? $value : null;
    }

    /**
     * @return list<mixed>
     * @throws \RuntimeException
     */
    public static function requireBatch(mixed $values, int $expected): array
    {
        if (!is_array($values) || count($values) !== $expected || !array_is_list($values)) {
            throw new \RuntimeException('Cache backend returned an incomplete or invalid batch.');
        }

        return $values;
    }

    /** @throws CacheInvalidArgumentException */
    public static function requireMongoAcknowledgements(object $collection): void
    {
        if (!$collection instanceof Collection) {
            return;
        }
        $concern = $collection->getWriteConcern();
        if (in_array($concern->getW(), [0, -1], true) && $concern->getJournal() !== true) {
            throw new CacheInvalidArgumentException('MongoDB cache collections require acknowledged writes.');
        }
    }

    public static function scyllaExpiry(mixed $value): ?int
    {
        if (is_object($value)) {
            if (is_callable([$value, 'toInt'])) {
                return self::nativeInteger($value->toInt());
            }
            if (is_callable([$value, '__toString'])) {
                $value = (string) $value;
            }
        }

        return is_float($value) || is_numeric($value) ? (int) $value : null;
    }

    public static function scyllaString(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_object($value) && is_callable([$value, 'toBinaryString'])) {
            return self::nullableString($value->toBinaryString());
        }

        if (is_object($value) && is_callable([$value, '__toString'])) {
            return (string) $value;
        }

        return null;
    }

    private static function nativeInteger(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    /**
     * @phpstan-return array<string, mixed>|null
     * @param object $value The value argument.
     */
    private static function normalizeFromToArray(object $value): ?array
    {
        $toArray = [$value, 'toArray'];
        if (!is_callable($toArray)) {
            return null;
        }

        $arrayValue = $toArray();

        return is_array($arrayValue) ? self::normalizeAssoc($arrayValue) : null;
    }
}
