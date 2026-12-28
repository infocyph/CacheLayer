<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Memoize;

use Exception;

/** @internal */
final readonly class ExpiringMemoizedValue
{
    private float $expiresAt;

    public function __construct(private mixed $value, float $ttl, private ?Exception $failure = null)
    {
        $this->expiresAt = (float) hrtime(true) / 1e9 + $ttl;
    }

    public function isLive(): bool
    {
        return (float) hrtime(true) / 1e9 < $this->expiresAt;
    }

    /** @throws Exception */
    public function result(): mixed
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->value;
    }
}
