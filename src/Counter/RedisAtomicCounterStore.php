<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Counter;

use Infocyph\CacheLayer\Cache\CacheInput;
use Infocyph\CacheLayer\Counter\Exception\AtomicCounterException;
use Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException;
use Infocyph\CacheLayer\Support\RedisValueGuard;

final readonly class RedisAtomicCounterStore implements AtomicCounterStoreInterface
{
    private const string BOUNDED_CHANGE_GUARD = <<<'LUA'
local value = current or '0'
if less(value, ARGV[3]) or less(ARGV[4], value) then return {'limited'} end
LUA;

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

    private const string RESET_SCRIPT = <<<'LUA'
if current ~= ARGV[1] then return 0 end
if ARGV[3] == '-1' then
    redis.call('SET', KEYS[1], ARGV[2], 'KEEPTTL')
else
    redis.call('SET', KEYS[1], ARGV[2], 'EX', ARGV[3])
end
return 1
LUA;

    private const string SLIDING_CHANGE = <<<'LUA'
local base = 1000000000
local function parts(value)
    local negative = value:sub(1, 1) == '-'
    local digits = negative and value:sub(2) or value
    local sign = negative and -1 or 1
    return sign * (tonumber(digits:sub(1, -10)) or 0), sign * tonumber(digits:sub(-9))
end

local high, low = parts(current or '0')
local deltaHigh, deltaLow = parts(ARGV[1])
low = low + deltaLow
high = high + deltaHigh + math.floor(low / base)
low = low % base
local sign = ''
if high < 0 then
    sign = '-'
    high = -high
    if low ~= 0 then
        high = high - 1
        low = base - low
    end
end
local result = sign .. (high == 0 and string.format('%.0f', low) or string.format('%.0f%09.0f', high, low))
if less(result, ARGV[3]) or less(ARGV[4], result) then
    return redis.error_reply('ERR counter overflow')
end
redis.call('SET', KEYS[1], result, 'EX', ARGV[2])
return {result, current and '0' or '1'}
LUA;

    private const string VALIDATE_COUNTER = <<<'LUA'
local function less(left, right)
    local negative = left:sub(1, 1) == '-'
    if negative ~= (right:sub(1, 1) == '-') then return negative end
    if #left ~= #right then
        if negative then return #left > #right end
        return #left < #right
    end
    if negative then return left > right end
    return left < right
end

local current = redis.call('GET', KEYS[1])
if current and ((current ~= '0' and not current:match('^%-?[1-9]%d*$'))
    or less(current, '-9223372036854775808') or less('9223372036854775807', current)) then
    return redis.error_reply('ERR invalid stored counter')
end
LUA;

    private string $namespace;

    /**
     * @throws AtomicCounterException
     */
    public function __construct(
        private \Redis|\RedisCluster $client,
        string $namespace = 'default',
    ) {
        if (!class_exists(\Redis::class)) {
            throw new AtomicCounterException('phpredis extension not loaded');
        }

        try {
            if ($client instanceof \RedisCluster) {
                RedisValueGuard::assertClusterDriver();
            }
            $this->namespace = CacheInput::namespace($namespace);
        } catch (CacheInvalidArgumentException|\RuntimeException $failure) {
            throw new AtomicCounterException($failure->getMessage(), 0, $failure);
        }
    }

    /**
     * Apply a signed change only when the new value lies in the inclusive range.
     * A missing counter starts from zero. A rejected change leaves it untouched.
     * @throws AtomicCounterException
     */
    public function changeBounded(string $key, int $by, int $minimum, int $maximum, ?int $ttlSeconds = null): ?AtomicCounterValue
    {
        if ($by === 0 || $minimum > $maximum) {
            throw new AtomicCounterException('A bounded counter requires a nonzero change and an ordered range.');
        }

        $mapped = $this->map($key);
        $ttl = $this->normalizeTtl($ttlSeconds);
        if ($by < 0) {
            $highest = PHP_INT_MAX + $by;
            if ($minimum > $highest) {
                return null;
            }
            $lower = $minimum - $by;
            $upper = min($maximum, $highest) - $by;
        } else {
            $lowest = PHP_INT_MIN + $by;
            if ($maximum < $lowest) {
                return null;
            }
            $lower = max($minimum, $lowest) - $by;
            $upper = $maximum - $by;
        }

        $result = $this->execute(self::VALIDATE_COUNTER . "\n" . self::BOUNDED_CHANGE_GUARD . "\n" . self::INCREMENT_SCRIPT, [
            $mapped, (string) $by, (string) $ttl, (string) $lower, (string) $upper,
        ]);

        return $result === ['limited'] ? null : $this->decodeChange($result);
    }

    /**
     * Apply a signed change and renew its expiration in one native operation.
     * @throws AtomicCounterException
     */
    public function changeSliding(string $key, int $by, int $ttlSeconds): AtomicCounterValue
    {
        if ($by === 0) {
            throw new AtomicCounterException('A sliding counter requires a nonzero change.');
        }

        return $this->decodeChange($this->execute(self::VALIDATE_COUNTER . "\n" . self::SLIDING_CHANGE, [
            $this->map($key), (string) $by, (string) $this->normalizeTtl($ttlSeconds),
            (string) PHP_INT_MIN, (string) PHP_INT_MAX,
        ]));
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
        $mapped = $this->map($key);
        $this->assertImmediateCommands();

        return self::deleteSucceeded($this->client->del($mapped));
    }

    /**
     * @throws AtomicCounterException
     */
    #[\Override]
    public function get(string $key): ?int
    {
        $mapped = $this->map($key);
        if ($this->client instanceof \RedisCluster) {
            // EVAL is routed to the slot primary, even when the host client allows replica reads.
            $reply = $this->execute("return {redis.call('GET', KEYS[1])}", [$mapped]);
            if (!is_array($reply) || !array_key_exists(0, $reply)) {
                throw new AtomicCounterException('Unable to read atomic counter.');
            }

            return $this->readCounter($reply[0]);
        }
        $this->assertImmediateCommands();
        $this->client->clearLastError();

        try {
            $value = $this->client->get($mapped);
        } catch (\RedisException $failure) {
            throw new AtomicCounterException('Unable to read atomic counter.', 0, $failure);
        }
        if ($value === false && is_string($this->client->getLastError())) {
            throw new AtomicCounterException('Unable to read atomic counter.');
        }

        return $this->readCounter($value);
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

    /**
     * Replace the expected value and preserve the current TTL unless a new TTL is supplied.
     * @throws AtomicCounterException
     */
    public function resetIfEquals(string $key, int $expected, int $replacement = 0, ?int $ttlSeconds = null): bool
    {
        $result = $this->execute(self::VALIDATE_COUNTER . "\n" . self::RESET_SCRIPT, [
            $this->map($key), (string) $expected, (string) $replacement, (string) $this->normalizeTtl($ttlSeconds),
        ]);

        return match ($result) {
            1 => true,
            0 => false,
            default => throw new AtomicCounterException('Unable to reset atomic counter.'),
        };
    }

    private static function deleteSucceeded(mixed $result): bool
    {
        return is_int($result) && $result >= 0;
    }

    /** @throws AtomicCounterException */
    private function assertImmediateCommands(): void
    {
        if ($this->client->getMode() !== \Redis::ATOMIC) {
            throw new AtomicCounterException('Atomic counters require a client outside a transaction or pipeline.');
        }
    }

    /**
     * @throws AtomicCounterException
     */
    private function change(string $key, int $by, ?int $ttlSeconds): AtomicCounterValue
    {
        $result = $this->execute(self::INCREMENT_SCRIPT, [$this->map($key), (string) $by, (string) $this->normalizeTtl($ttlSeconds)]);

        return $this->decodeChange($result);
    }

    /** @throws AtomicCounterException */
    private function decodeChange(mixed $result): AtomicCounterValue
    {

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
     * @param list<string> $arguments
     * @return array<mixed>|int
     * @throws AtomicCounterException
     */
    private function execute(string $script, array $arguments): array|int
    {
        try {
            $reply = RedisValueGuard::evaluateScript($this->client, $script, $arguments, 1, false);
        } catch (\RuntimeException $failure) {
            throw new AtomicCounterException('Atomic counter request failed.', 0, $failure);
        }
        if (!is_array($reply) && !is_int($reply)) {
            throw new AtomicCounterException('Atomic counter request returned an invalid reply.');
        }

        return $reply;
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
