<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Cache\CacheRecord;
use Infocyph\CacheLayer\Cache\Item\CacheItem;
use Infocyph\CacheLayer\Serializer\ClosureSerializer;
use Infocyph\CacheLayer\Support\BoundedValueTraversal;
use InvalidArgumentException;
use Psr\Cache\CacheItemInterface;
use RuntimeException;
use Throwable;

final readonly class CachePayloadCodec
{
    private const string BOUND_SIGNED_PREFIX = 'cl3-sig:';

    private const string COMPRESSED_PREFIX = 'cl2-gz:';

    private const string PLAIN_PREFIX = 'cl2:';

    private const string SIGNATURE_PURPOSE = 'cache-record:v3';

    private CacheOptions $options;

    /** @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException */
    public function __construct(?CacheOptions $options = null)
    {
        $this->options = $options ?? new CacheOptions();
    }

    /**
     * @return array{ttl:int|null,expiresAt:int|null}
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    public static function expirationFromItem(CacheItemInterface $item): array
    {
        $expiresAt = $item instanceof CacheItem ? $item->expirationTimestamp() : null;

        return [
            'ttl' => $expiresAt === null ? null : CacheInput::relativeTtl($expiresAt, time()),
            'expiresAt' => $expiresAt,
        ];
    }

    public static function isExpired(?int $expiresAt, ?int $now = null): bool
    {
        return $expiresAt !== null && $expiresAt <= ($now ?? time());
    }

    public static function toDateTime(?int $expiresAt): ?DateTimeInterface
    {
        return $expiresAt === null ? null : new DateTimeImmutable()->setTimestamp($expiresAt);
    }

    public function decode(
        string $blob,
        ?string $storageIdentity = null,
        ?string $key = null,
    ): ?CacheRecord {
        if ($this->isPayloadTooLarge($blob)) {
            return null;
        }

        $verified = $this->verifyAndExtractSignature($blob, $storageIdentity, $key);
        if ($verified === null) {
            return null;
        }

        $serialized = $this->expandPayload($verified);
        if ($serialized === null || $this->isPayloadTooLarge($serialized)) {
            return null;
        }

        try {
            $decoded = $this->unserializeNative($serialized);
            if (is_array($decoded)) {
                if (array_key_exists('value', $decoded)) {
                    BoundedValueTraversal::assertSafe($decoded['value']);
                }
                if (array_key_exists('tags', $decoded)) {
                    BoundedValueTraversal::assertSafe($decoded['tags']);
                }
            }
        } catch (Throwable) {
            return null;
        }

        return $this->normalizeRecord($decoded);
    }

    /**
     * @param array<int|string, string> $tags
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function encode(
        mixed $value,
        ?int $expiresAt,
        array $tags = [],
        ?string $namespaceGeneration = null,
        ?string $storageIdentity = null,
        ?string $key = null,
    ): string {
        BoundedValueTraversal::assertSafe($tags);
        [$encoding, $encodedValue] = $this->encodeValue($value);
        $serialized = serialize([
            'format' => 2,
            'encoding' => $encoding,
            'value' => $encodedValue,
            'expires' => $expiresAt,
            'tags' => $tags,
            'namespace' => $namespaceGeneration,
        ]);
        if ($this->isPayloadTooLarge($serialized)) {
            throw new RuntimeException('The encoded cache record exceeds the configured payload limit.');
        }

        $payload = self::PLAIN_PREFIX . $serialized;
        $threshold = $this->options->compressionThreshold;
        if ($threshold !== null && strlen($serialized) >= $threshold && function_exists('gzencode')) {
            $compressed = gzencode($serialized, $this->options->compressionLevel);
            if (is_string($compressed)
                && strlen(self::COMPRESSED_PREFIX) + 4 * intdiv(strlen($compressed) + 2, 3) < strlen($payload)) {
                $payload = self::COMPRESSED_PREFIX . base64_encode($compressed);
            }
        }

        $encoded = $this->attachSignature($payload, $storageIdentity, $key);
        if ($this->isPayloadTooLarge($encoded)) {
            throw new RuntimeException('The stored cache payload exceeds the configured payload limit.');
        }

        return $encoded;
    }

    /** @phpstan-assert-if-true =string $value */
    private static function isGeneration(mixed $value): bool
    {
        return is_string($value) && strlen($value) === 32 && ctype_xdigit($value);
    }

    /**
     * @throws InvalidArgumentException
     */
    private function assertNativeValueSupported(mixed $value): void
    {
        if ($value instanceof Closure) {
            throw new InvalidArgumentException('Closures must be cached as top-level values.');
        }
        if (is_resource($value)) {
            throw new InvalidArgumentException('Resource cache values are not supported.');
        }
        if (is_object($value) && !$this->options->allowObjects) {
            throw new InvalidArgumentException('Object cache values are disabled by security policy.');
        }
        if (!is_array($value)) {
            return;
        }
        foreach ($value as $item) {
            $this->assertNativeValueSupported($item);
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private function attachSignature(
        string $payload,
        ?string $storageIdentity,
        ?string $key,
    ): string {
        if ($this->options->integrityKey === null) {
            return $payload;
        }
        if ($storageIdentity === null || $key === null) {
            throw new InvalidArgumentException(
                'Signed cache payloads require a logical storage identity and key.',
            );
        }

        $signature = hash_hmac(
            'sha256',
            $this->signatureInput($payload, $storageIdentity, $key),
            $this->options->integrityKey,
        );

        return self::BOUND_SIGNED_PREFIX . $signature . ':' . $payload;
    }

    private function containsUnsupportedDecodedValue(mixed $value): bool
    {
        if ($value instanceof Closure || is_resource($value)) {
            return true;
        }
        if (is_object($value)) {
            return !$this->options->allowObjects;
        }
        if (!is_array($value)) {
            return false;
        }

        return array_any(
            $value,
            fn(mixed $item): bool => $this->containsUnsupportedDecodedValue($item),
        );
    }

    /**
     * @param array<mixed> $record
     * @return array{valid:bool, value:mixed}
     */
    private function decodeValue(array $record): array
    {
        $encoding = $record['encoding'] ?? null;
        $value = $record['value'] ?? null;
        if ($encoding === 'closure') {
            if (!$this->options->allowClosures || !is_string($value)) {
                return ['valid' => false, 'value' => null];
            }

            try {
                return ['valid' => true, 'value' => ClosureSerializer::unserialize($value)];
            } catch (Throwable) {
                return ['valid' => false, 'value' => null];
            }
        }
        if ($encoding !== 'native' || $this->containsUnsupportedDecodedValue($value)) {
            return ['valid' => false, 'value' => null];
        }

        return ['valid' => true, 'value' => $value];
    }

    /**
     * @return array{0:'closure'|'native', 1:mixed}
     * @throws InvalidArgumentException
     */
    private function encodeValue(mixed $value): array
    {
        if ($value instanceof Closure) {
            if (!$this->options->allowClosures) {
                throw new InvalidArgumentException('Closure cache values are disabled by security policy.');
            }

            return ['closure', ClosureSerializer::serialize($value)];
        }

        BoundedValueTraversal::assertSafe($value);
        $this->assertNativeValueSupported($value);

        return ['native', $value];
    }

    private function expandPayload(string $payload): ?string
    {
        if (str_starts_with($payload, self::PLAIN_PREFIX)) {
            return substr($payload, strlen(self::PLAIN_PREFIX));
        }
        if (!str_starts_with($payload, self::COMPRESSED_PREFIX)) {
            return null;
        }

        $compressed = base64_decode(substr($payload, strlen(self::COMPRESSED_PREFIX)), true);
        if (!is_string($compressed) || !function_exists('gzdecode')) {
            return null;
        }

        $maximumLength = $this->options->maxPayloadBytes === null
            ? 0
            : min($this->options->maxPayloadBytes, PHP_INT_MAX - 1) + 1;
        set_error_handler(static fn(): bool => true);

        try {
            $expanded = gzdecode($compressed, $maximumLength);
        } finally {
            restore_error_handler();
        }

        return is_string($expanded) ? $expanded : null;
    }

    private function isPayloadTooLarge(string $payload): bool
    {
        return $this->options->maxPayloadBytes !== null
            && strlen($payload) > $this->options->maxPayloadBytes;
    }

    private function normalizeRecord(mixed $decoded): ?CacheRecord
    {
        if (!is_array($decoded) || ($decoded['format'] ?? null) !== 2 || !array_key_exists('value', $decoded)) {
            return null;
        }

        $expiresAt = $decoded['expires'] ?? null;
        if ($expiresAt !== null && !is_int($expiresAt)) {
            return null;
        }

        $tags = $decoded['tags'] ?? null;
        if (!is_array($tags)) {
            return null;
        }
        $namespaceGeneration = $decoded['namespace'] ?? null;
        if ($namespaceGeneration !== null && !self::isGeneration($namespaceGeneration)) {
            return null;
        }

        $value = $this->decodeValue($decoded);
        if (!$value['valid']) {
            return null;
        }

        foreach ($tags as $generation) {
            if (!self::isGeneration($generation)) {
                return null;
            }
        }

        return new CacheRecord($value['value'], $expiresAt, $tags, $namespaceGeneration);
    }

    private function signatureInput(string $payload, string $storageIdentity, string $key): string
    {
        return self::SIGNATURE_PURPOSE
            . "\0" . strlen($storageIdentity) . ':' . $storageIdentity
            . "\0" . strlen($key) . ':' . $key
            . "\0" . $payload;
    }

    private function unserializeNative(string $payload): mixed
    {
        set_error_handler(static fn(): bool => true);

        try {
            return unserialize($payload, [
                'allowed_classes' => $this->options->allowObjects,
                // Include the record envelope around the validated value graph.
                'max_depth' => BoundedValueTraversal::MAX_DEPTH + 1,
            ]);
        } finally {
            restore_error_handler();
        }
    }

    private function unsignedPayload(string $blob): ?string
    {
        return str_starts_with($blob, self::BOUND_SIGNED_PREFIX) ? null : $blob;
    }

    private function verifyAndExtractSignature(
        string $blob,
        ?string $storageIdentity,
        ?string $key,
    ): ?string {
        $integrityKey = $this->options->integrityKey;
        if ($integrityKey === null) {
            return $this->unsignedPayload($blob);
        }
        if ($storageIdentity === null || $key === null
            || !str_starts_with($blob, self::BOUND_SIGNED_PREFIX)) {
            return null;
        }

        $separator = strpos($blob, ':', strlen(self::BOUND_SIGNED_PREFIX));
        if ($separator === false) {
            return null;
        }

        $signature = substr(
            $blob,
            strlen(self::BOUND_SIGNED_PREFIX),
            $separator - strlen(self::BOUND_SIGNED_PREFIX),
        );
        $payload = substr($blob, $separator + 1);
        if (strlen($signature) !== 64 || !ctype_xdigit($signature)) {
            return null;
        }

        $message = $this->signatureInput($payload, $storageIdentity, $key);
        $signature = strtolower($signature);
        if (hash_equals(hash_hmac('sha256', $message, $integrityKey), $signature)) {
            return $payload;
        }
        foreach ($this->options->previousIntegrityKeys as $previousKey) {
            if (hash_equals(hash_hmac('sha256', $message, $previousKey), $signature)) {
                return $payload;
            }
        }

        return null;
    }
}
