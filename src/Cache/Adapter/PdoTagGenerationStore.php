<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cache\Adapter;

use PDO;
use PDOException;
use RuntimeException;

/** @internal */
final class PdoTagGenerationStore
{
    private const int BATCH_SIZE = 250;

    private const int INSERT_BATCH_SIZE = 200;

    private const string KIND_TAG = 'tag';

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     * @throws RuntimeException
     */
    public static function getOrInitialize(
        PDO $pdo,
        string $driver,
        string $table,
        string $namespace,
        array $tags,
    ): array {
        if ($tags === []) {
            return [];
        }

        $stored = self::fetch($pdo, $table, $namespace, $tags);
        $generations = [];
        $missing = [];
        foreach ($tags as $tag) {
            $generation = self::normalize($stored[$tag] ?? null);
            if ($generation !== null) {
                $generations[$tag] = $generation;

                continue;
            }
            if (array_key_exists($tag, $stored)) {
                throw new RuntimeException('PDO tag generation contains invalid state.');
            }
            $missing[] = [$tag, bin2hex(random_bytes(16))];
        }

        if ($missing === []) {
            return $generations;
        }

        self::insertMissing($pdo, $driver, $table, $namespace, $missing);
        $actual = self::fetch($pdo, $table, $namespace, array_column($missing, 0));
        foreach ($missing as [$tag]) {
            $generation = self::normalize($actual[$tag] ?? null);
            if ($generation === null) {
                throw new RuntimeException('Unable to initialize PDO tag generation.');
            }
            $generations[$tag] = $generation;
        }

        return $generations;
    }

    /**
     * @param list<string> $tags
     * @return array<int|string, string>
     */
    private static function fetch(PDO $pdo, string $table, string $namespace, array $tags): array
    {
        $stored = [];
        foreach (array_chunk($tags, self::BATCH_SIZE) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $statement = $pdo->prepare(
                "SELECT cache_key, payload FROM {$table} "
                . "WHERE namespace = ? AND kind = ? AND cache_key IN ({$marks})",
            );
            $statement->execute([$namespace, self::KIND_TAG, ...$chunk]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                if (!is_string($row['cache_key'] ?? null)) {
                    continue;
                }
                $payload = AdapterValueNormalizer::pdoPayload($row['payload'] ?? null, 32);
                if (is_string($payload)) {
                    $stored[$row['cache_key']] = $payload;
                }
            }
        }

        return $stored;
    }

    /** @throws PDOException */
    private static function insertGeneric(PDO $pdo, string $table, string $namespace, string $tag, string $value): void
    {
        try {
            $pdo->prepare("INSERT INTO {$table} (namespace, kind, cache_key, payload, expires) VALUES (?, ?, ?, ?, NULL)")
                ->execute([$namespace, self::KIND_TAG, $tag, $value]);
        } catch (PDOException $failure) {
            if (self::normalize(self::fetch($pdo, $table, $namespace, [$tag])[$tag] ?? null) === null) {
                throw $failure;
            }
        }
    }

    /**
     * @param non-empty-list<array{string, string}> $missing
     * @throws PDOException
     */
    private static function insertMissing(
        PDO $pdo,
        string $driver,
        string $table,
        string $namespace,
        array $missing,
    ): void {
        $sql = "INSERT INTO {$table} (namespace, kind, cache_key, payload, expires) VALUES ";
        $conflict = match ($driver) {
            'pgsql', 'sqlite' => 'ON CONFLICT(namespace, kind, cache_key) DO NOTHING',
            'mysql', 'mariadb' => 'ON DUPLICATE KEY UPDATE cache_key = cache_key',
            default => null,
        };
        if ($conflict === null) {
            foreach ($missing as [$tag, $generation]) {
                self::insertGeneric($pdo, $table, $namespace, $tag, $generation);
            }

            return;
        }

        foreach (array_chunk($missing, self::INSERT_BATCH_SIZE) as $chunk) {
            $values = implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, NULL)'));
            $parameters = [];
            foreach ($chunk as [$tag, $generation]) {
                array_push($parameters, $namespace, self::KIND_TAG, $tag, $generation);
            }
            $pdo->prepare($sql . $values . ' ' . $conflict)->execute($parameters);
        }
    }

    private static function normalize(mixed $value): ?string
    {
        return is_string($value) && strlen($value) === 32 && ctype_xdigit($value)
            ? strtolower($value)
            : null;
    }
}
