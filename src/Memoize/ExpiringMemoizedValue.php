<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Memoize;

use Closure;
use Exception;

/** @internal */
final class ExpiringMemoizedValue
{
    private readonly ?float $expiresAt;

    /** @var (Closure(int): void)|null */
    private ?Closure $release = null;

    private int $retainedBytes = 0;

    public function __construct(private readonly mixed $value, ?float $ttl, private readonly ?Exception $failure = null)
    {
        $this->expiresAt = $ttl === null ? null : (float) hrtime(true) / 1e9 + $ttl;
    }

    public function __destruct()
    {
        if ($this->release !== null) {
            ($this->release)($this->retainedBytes);
        }
    }

    /** @param Closure(int): void $release */
    public function account(int $bytes, Closure $release): void
    {
        $this->retainedBytes = $bytes;
        $this->release = $release;
    }

    public function isLive(): bool
    {
        return $this->expiresAt === null || (float) hrtime(true) / 1e9 < $this->expiresAt;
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
