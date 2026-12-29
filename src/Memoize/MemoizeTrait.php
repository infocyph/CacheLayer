<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Memoize;

trait MemoizeTrait
{
    /** @var array<string, mixed> */
    private array $__memo = [];

    private int $__memoGeneration = 0;

    /** @var array<string, array{generation:int, producers:int}> */
    private array $__memoPending = [];

    protected function memoize(string $key, callable $producer): mixed
    {
        if (array_key_exists($key, $this->__memo)) {
            return $this->__memo[$key];
        }

        $this->__memoPending[$key] ??= ['generation' => ++$this->__memoGeneration, 'producers' => 0];
        $generation = $this->__memoPending[$key]['generation'];
        ++$this->__memoPending[$key]['producers'];

        try {
            $value = $producer();
            if (array_key_exists($key, $this->__memoPending) && $this->__memoPending[$key]['generation'] === $generation
                && !array_key_exists($key, $this->__memo)) {
                $this->__memo[$key] = $value;
            }

            return $value;
        } finally {
            if (array_key_exists($key, $this->__memoPending) && $this->__memoPending[$key]['generation'] === $generation
                && --$this->__memoPending[$key]['producers'] === 0) {
                unset($this->__memoPending[$key]);
            }
        }
    }

    protected function memoizeClear(?string $key = null): void
    {
        if ($key === null) {
            $this->__memo = $this->__memoPending = [];

            return;
        }

        unset($this->__memo[$key], $this->__memoPending[$key]);
    }
}
