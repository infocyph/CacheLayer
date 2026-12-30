<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Serializer;

use Closure;
use InvalidArgumentException;
use Throwable;

use function Opis\Closure\serialize as opis_serialize;
use function Opis\Closure\unserialize as opis_unserialize;

final class ClosureSerializer
{
    private const string PREFIX = 'cls1:';

    public static function isSerialized(string $payload): bool
    {
        return self::decodePayload($payload) !== null;
    }

    public static function serialize(Closure $closure): string
    {
        return self::PREFIX . base64_encode(opis_serialize($closure));
    }

    /** @throws InvalidArgumentException */
    public static function signed(#[\SensitiveParameter] string $key): SignedClosureSerializer
    {
        return new SignedClosureSerializer($key);
    }

    /** @throws InvalidArgumentException */
    public static function unserialize(string $payload): Closure
    {
        $serialized = self::decodePayload($payload);
        if ($serialized === null) {
            throw new InvalidArgumentException('Invalid serialized Closure payload.');
        }

        try {
            $closure = opis_unserialize($serialized);
        } catch (Throwable $failure) {
            throw new InvalidArgumentException('Unable to unserialize Closure payload.', 0, $failure);
        }
        if (!$closure instanceof Closure) {
            throw new InvalidArgumentException('Serialized payload does not contain a Closure.');
        }

        return $closure;
    }

    private static function decodePayload(string $payload): ?string
    {
        if (!str_starts_with($payload, self::PREFIX)) {
            return null;
        }
        $encoded = substr($payload, strlen(self::PREFIX));
        $serialized = $encoded === '' ? false : base64_decode($encoded, true);

        return $serialized === false ? null : $serialized;
    }
}
