<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache\Support;

use Fiber;

final readonly class PausingArrayCacheValue
{
    public function __construct(private bool $pauseOnRead = false) {}

    /** @return array{} */
    public function __serialize(): array
    {
        if (!$this->pauseOnRead) {
            Fiber::suspend();
        }

        return [];
    }

    /** @param array{} $data */
    public function __unserialize(array $data): void
    {
        $this->pauseOnRead = true;
        Fiber::suspend();
    }
}
