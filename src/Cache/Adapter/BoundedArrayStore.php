<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use Infocyph\CacheLayer\Cache\CacheRecord;

/** @internal Disposable process-local records and their capacity accounting. */
final class BoundedArrayStore
{
    private int $bytes = 0;

    private int $evictions = 0;

    /** @var array<string, int> */
    private array $expirations = [];

    /** @var array<string, CacheRecord|string> */
    private array $records = [];

    private int $writesSinceSweep = 0;

    public function __construct(private readonly ?int $maxEntries, private readonly ?int $maxBytes) {}

    /**
     * @param array<string, int> $deadlines
     * @return list<string>
     */
    public static function expiredKeys(array &$deadlines, int $limit = 16): array
    {
        $limit = min($limit, count($deadlines));
        $now = time();
        $expired = [];
        for ($remaining = $limit; $remaining > 0 && ($key = array_key_first($deadlines)) !== null; --$remaining) {
            $deadline = $deadlines[$key];
            unset($deadlines[$key]);
            if ($deadline <= $now) {
                $expired[] = $key;
            } else {
                $deadlines[$key] = $deadline;
            }
        }

        return $expired;
    }

    public function clear(): void
    {
        $this->records = $this->expirations = [];
        $this->bytes = $this->writesSinceSweep = 0;
    }

    public function get(string $key): CacheRecord|string|null
    {
        return $this->records[$key] ?? null;
    }

    /** @return array<string, int> */
    public function metrics(): array
    {
        $metrics = ['retained_entries' => count($this->records), 'capacity_evictions' => $this->evictions];
        if ($this->maxBytes !== null) {
            $metrics['retained_encoded_bytes'] = $this->bytes;
        }

        return $metrics;
    }

    public function remove(string $key): void
    {
        if ($this->maxBytes !== null && is_string($record = $this->records[$key] ?? null)) {
            $this->bytes -= strlen($record);
        }
        unset($this->records[$key], $this->expirations[$key]);
    }

    public function removeIfUnchanged(string $key, string $observed): void
    {
        $current = $this->records[$key] ?? null;
        if (is_string($current) && hash_equals($observed, $current)) {
            $this->remove($key);
        }
    }

    public function save(string $key, CacheRecord|string $record, ?int $expiresAt): bool
    {
        $bytes = is_string($record) ? strlen($record) : 0;
        if ($this->maxBytes !== null && $bytes > $this->maxBytes) {
            return false;
        }

        $this->remove($key);
        $this->sweep($bytes);
        while ($this->needsCapacity($bytes)) {
            $oldest = array_key_first($this->records);
            if ($oldest === null) {
                return false;
            }
            $this->remove($oldest);
            ++$this->evictions;
        }

        $this->records[$key] = $record;
        if ($expiresAt !== null) {
            $this->expirations[$key] = $expiresAt;
        }
        if ($this->maxBytes !== null) {
            $this->bytes += $bytes;
        }

        return true;
    }

    public function touch(string $key, CacheRecord|string $observed): void
    {
        if (array_key_last($this->records) === $key) {
            return;
        }

        $current = $this->records[$key] ?? null;
        $unchanged = is_string($observed) ? is_string($current) && hash_equals($observed, $current) : $current === $observed;
        if ($unchanged) {
            unset($this->records[$key]);
            $this->records[$key] = $observed;
        }
    }

    private function needsCapacity(int $bytes): bool
    {
        return ($this->maxEntries !== null && count($this->records) >= $this->maxEntries)
            || ($this->maxBytes !== null && $bytes > $this->maxBytes - $this->bytes);
    }

    private function sweep(int $bytes): void
    {
        if ($this->expirations === [] || (++$this->writesSinceSweep < 16 && !$this->needsCapacity($bytes))) {
            return;
        }
        $this->writesSinceSweep = 0;
        foreach (self::expiredKeys($this->expirations) as $key) {
            $this->remove($key);
        }
    }
}
