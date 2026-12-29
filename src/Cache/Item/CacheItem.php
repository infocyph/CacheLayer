<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Item;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Infocyph\CacheLayer\Cache\Adapter\InternalCachePoolInterface;
use Infocyph\CacheLayer\Cache\CacheInput;
use Psr\Cache\CacheItemInterface;

final class CacheItem implements CacheItemInterface
{
    /**
     * @param DateTimeInterface|int|null $expiration An absolute date or Unix timestamp.
     * @param array<int|string, string> $tags
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    public function __construct(
        private readonly InternalCachePoolInterface $pool,
        private readonly string $key,
        private mixed $value = null,
        private readonly bool $hit = false,
        private DateTimeInterface|int|null $expiration = null,
        private array $tags = [],
    ) {
        CacheInput::key($key);
    }

    public function belongsTo(InternalCachePoolInterface $pool): bool
    {
        return $this->pool === $pool;
    }

    /** @internal */
    public function expirationTimestamp(): ?int
    {
        return $this->expiration instanceof DateTimeInterface ? $this->expiration->getTimestamp() : $this->expiration;
    }

    /** @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException */
    #[\Override]
    public function expiresAfter(int|DateInterval|null $time): static
    {
        $this->expiration = match (true) {
            $time === null => null,
            is_int($time) => CacheInput::expiryTimestamp($time, time()),
            default => new DateTimeImmutable()->add($time),
        };

        return $this;
    }

    #[\Override]
    public function expiresAt(?DateTimeInterface $expiration): static
    {
        $this->expiration = $expiration;

        return $this;
    }

    #[\Override]
    public function get(): mixed
    {
        return $this->value;
    }

    #[\Override]
    public function getKey(): string
    {
        return $this->key;
    }

    /** @return array<int|string, string> */
    public function getTagGenerations(): array
    {
        return $this->tags;
    }

    #[\Override]
    public function isHit(): bool
    {
        return $this->hit && ($this->expiration === null || $this->expirationTimestamp() > time());
    }

    public function save(): static
    {
        $this->pool->internalPersist($this);

        return $this;
    }

    public function saveDeferred(): static
    {
        $this->pool->internalQueue($this);

        return $this;
    }

    #[\Override]
    public function set(mixed $value): static
    {
        $this->value = $value;

        return $this;
    }

    /**
     * @param array<int|string, string> $tags
     */
    public function setTagGenerations(array $tags): static
    {
        $this->tags = $tags;

        return $this;
    }

    /** @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException */
    public function ttlSeconds(): ?int
    {
        $expiresAt = $this->expirationTimestamp();

        return $expiresAt === null ? null : CacheInput::relativeTtl($expiresAt, time());
    }
}
