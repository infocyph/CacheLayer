<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache;

use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;

final readonly class CacheOptions
{
    /** @var list<non-empty-string> */
    public array $previousIntegrityKeys;

    /**
     * @param array<mixed> $previousIntegrityKeys
     * @throws CacheInvalidArgumentException
     */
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
        #[\SensitiveParameter]
        array $previousIntegrityKeys = [],
        public ?int $redisPipelineChunkSize = null,
        public ?int $maxBatchKeys = null,
        public bool $detailedMetrics = false,
        public bool $redisScriptCache = false,
        public ?int $maxDeferredBytes = null,
    ) {
        if ($integrityKey === '') {
            throw new CacheInvalidArgumentException('The payload integrity key must be null or non-empty.');
        }
        self::requirePositive($maxPayloadBytes, 'maximum payload size');
        self::requirePositive($compressionThreshold, 'compression threshold');
        if ($compressionLevel < 1 || $compressionLevel > 9) {
            throw new CacheInvalidArgumentException('The compression level must be between 1 and 9.');
        }
        self::requirePositive($maxDeferredEntries, 'maximum number of deferred entries');
        self::requirePositive($maxDeferredBytes, 'maximum encoded deferred bytes');
        self::requirePositive($redisPipelineChunkSize, 'Redis pipeline chunk size');
        self::requirePositive($maxBatchKeys, 'maximum number of keys in a batch');
        $this->previousIntegrityKeys = self::validatePreviousIntegrityKeys($integrityKey, $previousIntegrityKeys);
        $this->validateRememberPolicy();
    }

    /** @throws CacheInvalidArgumentException */
    private static function requirePositive(?int $value, string $setting): void
    {
        if ($value !== null && $value < 1) {
            throw new CacheInvalidArgumentException("The {$setting} must be positive or null.");
        }
    }

    /**
     * @param array<mixed> $keys
     * @return list<non-empty-string>
     * @throws CacheInvalidArgumentException
     */
    private static function validatePreviousIntegrityKeys(
        #[\SensitiveParameter]
        ?string $activeKey,
        #[\SensitiveParameter]
        array $keys,
    ): array {
        if ($keys === []) {
            return [];
        }
        if ($activeKey === null || !array_is_list($keys) || count($keys) > 4) {
            throw new CacheInvalidArgumentException('Previous integrity keys require an active key and a list of at most four keys.');
        }

        $validated = [];
        foreach ($keys as $key) {
            if (!is_string($key) || $key === '' || $key === $activeKey || in_array($key, $validated, true)) {
                throw new CacheInvalidArgumentException('Previous integrity keys must be distinct, non-empty strings other than the active key.');
            }
            $validated[] = $key;
        }

        return $validated;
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
