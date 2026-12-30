<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Support;

use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use ReflectionMethod;

/** @internal */
final class MemcachedValueGuard
{
    private const int MAX_RELATIVE_SECONDS = 2_592_000;

    /** Preserve the native CAS token representation, including unsigned decimal strings. */
    public static function casToken(mixed $token): string|int|float|null
    {
        if (is_int($token) || is_float($token)) {
            return $token;
        }

        return is_string($token) && preg_match('/^[0-9]{1,20}$/D', $token) === 1 ? $token : null;
    }

    public static function compareAndSwap(
        \Memcached $client,
        string|int|float $token,
        string $key,
        string $value,
        int $expiration,
    ): bool {
        if (!is_string($token)) {
            return $client->cas($token, $key, $value, $expiration);
        }

        $method = new ReflectionMethod($client, 'cas');
        $nativeType = $method->getParameters()[0]->getType()?->__toString();
        $supportsDecimalTokens = $nativeType === 'mixed' || str_contains($nativeType ?? '', 'string')
            || ($nativeType === null && !$method->isInternal());

        // A float-only extension cannot compare a full-width decimal token exactly.
        return $supportsDecimalTokens && $method->getClosure($client)($token, $key, $value, $expiration) === true;
    }

    /** @throws CacheInvalidArgumentException */
    public static function expiration(?int $seconds, ?int $now = null): int
    {
        if ($seconds === null || $seconds <= 0) {
            return 0;
        }
        if ($seconds <= self::MAX_RELATIVE_SECONDS) {
            return $seconds;
        }

        $now ??= time();
        if ($seconds > PHP_INT_MAX - $now) {
            throw new CacheInvalidArgumentException('Memcached expiration exceeds the supported timestamp range.');
        }

        return $now + $seconds;
    }

    public static function replaceIfUnchanged(
        \Memcached $client,
        string $key,
        string $observed,
        string $replacement,
        int $expiration = 0,
    ): string|false {
        $entry = $client->get($key, null, \Memcached::GET_EXTENDED);
        if (!is_array($entry) || !is_string($entry['value'] ?? null)) {
            return false;
        }

        $current = $entry['value'];
        if ($current !== $observed) {
            return $current;
        }

        $cas = self::casToken($entry['cas'] ?? null);
        if ($cas === null || !self::compareAndSwap($client, $cas, $key, $replacement, $expiration)) {
            $latest = $client->get($key);

            return is_string($latest) ? $latest : false;
        }

        return $replacement;
    }
}
