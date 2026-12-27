<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache;

use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;

final readonly class CacheOptions
{
    /** @throws CacheInvalidArgumentException */
    public function __construct(
        #[\SensitiveParameter]
        public ?string $integrityKey = null,
        public ?int $maxPayloadBytes = 8_388_608,
        public ?int $compressionThreshold = null,
        public int $compressionLevel = 6,
        public bool $allowClosures = false,
        public bool $allowObjects = false,
        public bool $failOpen = true,
        public ?int $maxDeferredEntries = null,
        public float $rememberLockWaitSeconds = 5.0,
        public float $rememberLockLeaseSeconds = 30.0,
        public ?int $rememberTtlJitterPercent = null,
    ) {
        if ($integrityKey === '') {
            throw new CacheInvalidArgumentException('The payload integrity key must be null or non-empty.');
        }
        if ($maxPayloadBytes !== null && $maxPayloadBytes < 1) {
            throw new CacheInvalidArgumentException('The maximum payload size must be positive or null.');
        }
        if ($compressionThreshold !== null && $compressionThreshold < 1) {
            throw new CacheInvalidArgumentException('The compression threshold must be positive or null.');
        }
        if ($compressionLevel < 1 || $compressionLevel > 9) {
            throw new CacheInvalidArgumentException('The compression level must be between 1 and 9.');
        }
        if ($maxDeferredEntries !== null && $maxDeferredEntries < 1) {
            throw new CacheInvalidArgumentException('The maximum number of deferred entries must be positive or null.');
        }
        $this->validateRememberPolicy();
    }

    /** @throws CacheInvalidArgumentException */
    private function validateRememberPolicy(): void
    {
        if (!is_finite($this->rememberLockWaitSeconds) || $this->rememberLockWaitSeconds < 0.0) {
            throw new CacheInvalidArgumentException('The remember lock wait must be finite and nonnegative.');
        }
        if (!is_finite($this->rememberLockLeaseSeconds) || $this->rememberLockLeaseSeconds <= 0.0) {
            throw new CacheInvalidArgumentException('The remember lock lease must be finite and positive.');
        }
        $jitter = $this->rememberTtlJitterPercent;
        if ($jitter !== null && ($jitter < 0 || $jitter > 100)) {
            throw new CacheInvalidArgumentException('The remember TTL jitter percentage must be between 0 and 100.');
        }
    }
}
