<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Memoize;

use Closure;
use InvalidArgumentException;
use ReflectionFunction;

final class OnceMemoizer
{
    private const int LIMIT = 2048;

    private static ?self $instance = null;

    /** @var array<string, mixed> */
    private array $cache = [];

    private int $generation = 0;

    private function __construct(private readonly int $maxEntries = self::LIMIT) {}

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * @internal Create lifecycle-isolated memoization state.
     * @throws InvalidArgumentException
     */
    public static function isolated(int $maxEntries = self::LIMIT): self
    {
        if ($maxEntries < 1) {
            throw new InvalidArgumentException('Once memoization capacity must be positive.');
        }

        return new self($maxEntries);
    }

    public function flush(): void
    {
        ++$this->generation;
        $this->cache = [];
    }

    /** @throws \LogicException */
    public function once(callable $callback, int $callerOffset = 0): mixed
    {
        $key = $this->cacheKey($callback, $callerOffset);
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $generation = $this->generation;
        $value = $callback();
        if ($this->generation === $generation && !array_key_exists($key, $this->cache)) {
            $this->cache[$key] = $value;
            if (count($this->cache) > $this->maxEntries) {
                unset($this->cache[array_key_first($this->cache)]);
            }
        }

        return $value;
    }

    /** @throws \LogicException */
    private function cacheKey(callable $callback, int $callerOffset): string
    {
        $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4 + $callerOffset);
        $location = $bt[1 + $callerOffset] ?? [];
        $caller = $bt[2 + $callerOffset] ?? $location;
        $callerObject = $caller['object'] ?? null;

        return ($location['file'] ?? '(unknown)')
            . ':' . ($location['line'] ?? 0)
            . ':' . ($caller['class'] ?? '')
            . ':' . $this->normalizeCallerFunction($caller['function'] ?? '(unknown)')
            . ':' . (is_object($callerObject) ? CallableFingerprint::objectIdentity($callerObject) : '')
            . ':' . $this->callbackFingerprint($callback);
    }

    /** @throws \LogicException */
    private function callbackFingerprint(callable $callback): string
    {
        if ($callback instanceof Closure) {
            $reflection = new ReflectionFunction($callback);
            $bound = $reflection->getClosureThis();
            $file = $reflection->getFileName();

            return implode(':', [
                'closure',
                $file === false ? 'internal' : $file,
                $reflection->getStartLine(),
                $reflection->getEndLine(),
                $reflection->getClosureScopeClass()?->getName() ?? '',
                $bound === null ? '' : CallableFingerprint::objectIdentity($bound),
            ]);
        }

        return CallableFingerprint::callable($callback);
    }

    private function normalizeCallerFunction(string $callerFunction): string
    {
        if (str_starts_with($callerFunction, '{closure:')) {
            return '{closure}';
        }

        return $callerFunction;
    }
}
