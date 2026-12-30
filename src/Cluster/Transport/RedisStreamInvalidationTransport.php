<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cluster\Transport;

use Infocyph\CacheLayer\Cluster\Event\InvalidationBatch;
use Infocyph\CacheLayer\Cluster\Event\InvalidationEvent;
use Infocyph\CacheLayer\Cluster\Event\InvalidationEventType;
use Infocyph\CacheLayer\Cluster\Exception\ClusterTransportException;

final readonly class RedisStreamInvalidationTransport implements InvalidationTransportInterface
{
    /**
     * @throws ClusterTransportException
     */
    public function __construct(
        private \Redis $client,
        private string $prefix = 'cachelayer:invalidation:',
        private int $maxLength = 100_000,
    ) {
        if (!class_exists(\Redis::class)) {
            throw new ClusterTransportException('phpredis extension not loaded');
        }
        if ($prefix === '' || $maxLength < 1) {
            throw new ClusterTransportException('Redis Stream transport requires a prefix and positive maximum length.');
        }
    }

    /**
     * @throws \Infocyph\CacheLayer\Cluster\Exception\ClusterCacheException
     * @throws ClusterTransportException
     */
    #[\Override]
    public function consumeAfter(string $cluster, ?string $cursor, int $limit): InvalidationBatch
    {
        if ($limit < 1) {
            return new InvalidationBatch([]);
        }

        $stream = $this->stream($cluster);

        try {
            $streams = $this->client->xRead([$stream => $cursor ?? '0-0'], $limit);
        } catch (\RedisException $exception) {
            throw new ClusterTransportException('Unable to consume Redis Stream invalidation events.', 0, $exception);
        }

        if ($streams === []) {
            return new InvalidationBatch([]);
        }

        $entries = is_array($streams) ? ($streams[$stream] ?? null) : null;
        if (!is_array($entries)) {
            throw new ClusterTransportException('Redis Stream did not return a valid invalidation batch.');
        }

        $events = [];
        foreach ($entries as $id => $fields) {
            if (!is_string($id) || !is_array($fields)) {
                throw new ClusterTransportException('Redis Stream returned an invalid invalidation entry.');
            }
            $events[] = $this->eventFromFields($id, $fields);
        }

        return new InvalidationBatch($events);
    }

    /**
     * @throws ClusterTransportException
     */
    #[\Override]
    public function isCursorBefore(string $cursor, string $oldestAvailableId): bool
    {
        return $this->compareIds($cursor, $oldestAvailableId) < 0;
    }

    /**
     * @throws ClusterTransportException
     */
    #[\Override]
    public function newestAvailableId(string $cluster): ?string
    {
        return $this->boundary($cluster, true);
    }

    /**
     * @throws ClusterTransportException
     */
    #[\Override]
    public function oldestAvailableId(string $cluster): ?string
    {
        return $this->boundary($cluster, false);
    }

    /**
     * @throws ClusterTransportException
     */
    #[\Override]
    public function publish(InvalidationEvent $event): string
    {
        try {
            $id = $this->client->xAdd(
                $this->stream($event->cluster),
                '*',
                [
                    'cluster' => $event->cluster,
                    'namespace' => $event->namespace,
                    'type' => $event->type->value,
                    'identifier' => $event->identifier ?? '',
                    'has_identifier' => $event->identifier === null ? '0' : '1',
                    'origin' => $event->originNodeId,
                    'created_at' => (string) $event->createdAt,
                ],
                $this->maxLength,
                true,
            );
        } catch (\RedisException $exception) {
            throw new ClusterTransportException('Unable to publish Redis Stream invalidation event.', 0, $exception);
        }

        if (!is_string($id) || $id === '') {
            throw new ClusterTransportException('Redis Stream transport did not return an event ID.');
        }

        return $id;
    }

    /**
     * @throws ClusterTransportException
     */
    private function boundary(string $cluster, bool $newest): ?string
    {
        try {
            $entries = $newest
                ? $this->client->xRevRange($this->stream($cluster), '+', '-', 1)
                : $this->client->xRange($this->stream($cluster), '-', '+', 1);
        } catch (\RedisException $exception) {
            throw new ClusterTransportException('Unable to read Redis Stream invalidation boundary.', 0, $exception);
        }

        if ($entries === []) {
            return null;
        }

        $id = is_array($entries) ? array_key_first($entries) : null;
        if (!is_string($id)) {
            throw new ClusterTransportException('Redis Stream did not return a valid invalidation boundary.');
        }

        return $id;
    }

    /**
     * @param array $fields The normalized stream fields.
     * @phpstan-param array<string, mixed> $fields
     * @throws ClusterTransportException
     */
    private function clusterFromStreamEvent(array $fields): string
    {
        return $this->field($fields, 'cluster');
    }

    /**
     * @throws ClusterTransportException
     */
    private function compareIds(string $left, string $right): int
    {
        [$leftMilliseconds, $leftSequence] = $this->idParts($left);
        [$rightMilliseconds, $rightSequence] = $this->idParts($right);

        return $leftMilliseconds === $rightMilliseconds
            ? $this->compareUnsignedIntegers($leftSequence, $rightSequence)
            : $this->compareUnsignedIntegers($leftMilliseconds, $rightMilliseconds);
    }

    private function compareUnsignedIntegers(string $left, string $right): int
    {
        return strlen($left) === strlen($right)
            ? strcmp($left, $right)
            : strlen($left) <=> strlen($right);
    }

    /**
     * @param string $id The ID argument.
     * @param array $fields The fields argument.
     * @phpstan-param array<mixed, mixed> $fields
     * @throws ClusterTransportException
     * @throws \Infocyph\CacheLayer\Cluster\Exception\ClusterCacheException
     */
    private function eventFromFields(string $id, array $fields): InvalidationEvent
    {
        $fields = InvalidationTransportData::stringKeys($fields);
        $type = InvalidationEventType::tryFrom($this->field($fields, 'type'));
        if ($type === null) {
            throw new ClusterTransportException('Redis Stream event has an invalid event type.');
        }

        $hasIdentifier = $this->field($fields, 'has_identifier');
        if ($hasIdentifier !== '0' && $hasIdentifier !== '1') {
            throw new ClusterTransportException('Redis Stream event has an invalid has_identifier field.');
        }
        $identifier = $hasIdentifier === '1' ? $this->field($fields, 'identifier') : null;

        return new InvalidationEvent(
            $id,
            $this->clusterFromStreamEvent($fields),
            $this->field($fields, 'namespace'),
            $type,
            $identifier,
            $this->field($fields, 'origin'),
            InvalidationTransportData::unsignedInteger(
                $this->field($fields, 'created_at'),
                'created_at field',
                'Redis Stream event',
            ),
        );
    }

    /**
     * @param array $fields The normalized stream fields.
     * @param string $name The required field name.
     * @phpstan-param array<string, mixed> $fields
     * @throws ClusterTransportException
     */
    private function field(array $fields, string $name): string
    {
        return InvalidationTransportData::requiredString(
            $fields,
            $name,
            'Redis Stream event',
        );
    }

    /**
     * @param string $id The ID argument.
     * @return array The ID parts.
     * @phpstan-return array{string, string}
     * @throws ClusterTransportException
     */
    private function idParts(string $id): array
    {
        $parts = explode('-', $id, 2);
        if (count($parts) !== 2 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])) {
            throw new ClusterTransportException('Redis Stream event IDs must have the form milliseconds-sequence.');
        }

        return [
            ltrim($parts[0], '0') ?: '0',
            ltrim($parts[1], '0') ?: '0',
        ];
    }

    /**
     * @throws ClusterTransportException
     */
    private function stream(string $cluster): string
    {
        if ($cluster === '') {
            throw new ClusterTransportException('Redis Stream cluster name cannot be empty.');
        }

        return $this->prefix . $cluster;
    }
}
