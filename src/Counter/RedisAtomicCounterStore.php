<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Counter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Counter\Exception\AtomicCounterException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;

final readonly class RedisAtomicCounterStore implements AtomicCounterStoreInterface
{
    private const string COUNTER_PREFIX = 'cachelayer:counter:';

    private const string INCREMENT_SCRIPT = <<<'LUA'
if redis.call('EXISTS', KEYS[1]) == 0 then
    if ARGV[2] == '-1' then
        redis.call('SET', KEYS[1], ARGV[1])
    else
        redis.call('SET', KEYS[1], ARGV[1], 'EX', ARGV[2])
    end
    return { ARGV[1], '1' }
end
redis.call('INCRBY', KEYS[1], ARGV[1])
return { redis.call('GET', KEYS[1]), '0' }
LUA;

    private string $namespace;

    /**
     * @throws AtomicCounterException
     */
    public function __construct(
        private \Redis $client,
        string $namespace = 'default',
    ) {
        if (!class_exists(\Redis::class)) {
            throw new AtomicCounterException('phpredis extension not loaded');
        }

        try {
            $this->namespace = CacheInput::namespace($namespace);
        } catch (CacheInvalidArgumentException $failure) {
            throw new AtomicCounterException($failure->getMessage(), 0, $failure);
        }
    }

    /**
     * @throws AtomicCounterException
     */
    #[\Override]
    public function decrement(string $key, int $by = 1, ?int $ttlSeconds = null): AtomicCounterValue
    {
        if ($by < 1) {
            throw new AtomicCounterException('Atomic counter decrement value must be greater than zero.');
        }

        return $this->change($key, -$by, $ttlSeconds);
    }

    /**
     * @throws AtomicCounterException
     */
    #[\Override]
    public function delete(string $key): bool
    {
        return self::deleteSucceeded($this->client->del($this->map($key)));
    }

    /**
     * @throws AtomicCounterException
     */
    #[\Override]
    public function get(string $key): ?int
    {
        return $this->readCounter($this->client->get($this->map($key)));
    }

    /**
     * @throws AtomicCounterException
     */
    #[\Override]
    public function increment(string $key, int $by = 1, ?int $ttlSeconds = null): AtomicCounterValue
    {
        if ($by < 1) {
            throw new AtomicCounterException('Atomic counter increment value must be greater than zero.');
        }

        return $this->change($key, $by, $ttlSeconds);
    }

    private static function deleteSucceeded(mixed $result): bool
    {
        return is_int($result) && $result >= 0;
    }

    /**
     * @throws AtomicCounterException
     */
    private function change(string $key, int $by, ?int $ttlSeconds): AtomicCounterValue
    {
        $ttl = $this->normalizeTtl($ttlSeconds);

        try {
            $result = $this->client->eval(
                self::INCREMENT_SCRIPT,
                [$this->map($key), (string) $by, (string) $ttl],
                1,
            );
        } catch (\RedisException $failure) {
            throw new AtomicCounterException('Unable to update atomic counter.', 0, $failure);
        }

        if (!is_array($result) || !isset($result[0], $result[1]) || !is_string($result[0])) {
            throw new AtomicCounterException('Unable to update atomic counter.');
        }
        $initialized = match ($result[1]) {
            1, '1' => true,
            0, '0' => false,
            default => throw new AtomicCounterException('Unable to update atomic counter.'),
        };

        return new AtomicCounterValue($this->parseInteger($result[0]), $initialized);
    }

    /**
     * @throws AtomicCounterException
     */
    private function map(string $key): string
    {
        try {
            CacheInput::key($key);
        } catch (CacheInvalidArgumentException $failure) {
            throw new AtomicCounterException($failure->getMessage(), 0, $failure);
        }

        return self::COUNTER_PREFIX . $this->namespace . ':' . $key;
    }

    /**
     * @throws AtomicCounterException
     */
    private function normalizeTtl(?int $ttlSeconds): int
    {
        if ($ttlSeconds === null) {
            return -1;
        }

        if ($ttlSeconds < 1) {
            throw new AtomicCounterException('Atomic counter TTL must be greater than zero when provided.');
        }

        return $ttlSeconds;
    }

    /**
     * @throws AtomicCounterException
     */
    private function parseInteger(string $value): int
    {
        if (preg_match('/^-?\d+$/D', $value) !== 1) {
            throw new AtomicCounterException('Atomic counter contains a non-integer value.');
        }

        $negative = str_starts_with($value, '-');
        $digits = ltrim($negative ? substr($value, 1) : $value, '0');
        $digits = $digits === '' ? '0' : $digits;
        $limit = $negative ? substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($limit)
            || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
            throw new AtomicCounterException('Atomic counter value is outside the PHP integer range.');
        }

        return (int) (($negative && $digits !== '0' ? '-' : '') . $digits);
    }

    /** @throws AtomicCounterException */
    private function readCounter(mixed $value): ?int
    {
        if ($value === false || $value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new AtomicCounterException('Atomic counter contains a non-integer value.');
        }

        return $this->parseInteger($value);
    }
}
