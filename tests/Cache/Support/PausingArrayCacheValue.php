<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Tests\Cache\Support;

use Fiber;

final readonly class PausingArrayCacheValue
{
    public function __construct(
        private bool $pauseOnRead = false,
        private bool $pauseOnWriteAfterRead = false,
    ) {}

    /** @return array{pauseOnWriteAfterRead: bool} */
    public function __serialize(): array
    {
        if (!$this->pauseOnRead) {
            Fiber::suspend();
        }

        return ['pauseOnWriteAfterRead' => $this->pauseOnWriteAfterRead];
    }

    /** @param array{pauseOnWriteAfterRead: bool} $data */
    public function __unserialize(array $data): void
    {
        $this->pauseOnWriteAfterRead = $data['pauseOnWriteAfterRead'];
        $this->pauseOnRead = !$this->pauseOnWriteAfterRead;
        Fiber::suspend();
    }
}
