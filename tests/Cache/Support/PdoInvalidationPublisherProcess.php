<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cluster\Event\InvalidationEvent;
use Infocyph\CacheLayer\Cluster\Transport\Pdo\PdoInvalidationTransport;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/** @throws RuntimeException */
function publisherArgument(mixed $value): string
{
    if (!is_string($value)) {
        throw new RuntimeException('Invalid invalidation publisher argument.');
    }

    return $value;
}

/**
 * @param resource $stream
 * @throws RuntimeException
 */
function writePublisherState(mixed $stream, string $value): void
{
    if (!rewind($stream) || !ftruncate($stream, 0)
        || fwrite($stream, $value) !== strlen($value) || !fflush($stream)) {
        throw new RuntimeException('Unable to write publisher state.');
    }
}

/**
 * @return list<mixed>
 * @throws RuntimeException
 */
function publisherArguments(mixed $arguments): array
{
    if (!is_array($arguments) || !array_is_list($arguments) || count($arguments) !== 4) {
        throw new RuntimeException('Invalid concurrent invalidation publisher arguments.');
    }

    return $arguments;
}

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Invalid concurrent invalidation publisher invocation.');
}
$input = stream_get_contents(STDIN);
if (!is_string($input)) {
    throw new RuntimeException('Unable to read publisher arguments.');
}
$arguments = publisherArguments(json_decode($input, true, 512, JSON_THROW_ON_ERROR));

$dsn = publisherArgument($arguments[0] ?? null);
$user = publisherArgument($arguments[1] ?? null);
$password = publisherArgument($arguments[2] ?? null);
[$cluster, $identifier, $commit] = match ($arguments[3] ?? null) {
    'ordered' => ['ordered-cluster', 'second', true],
    'rollback' => ['rollback-cluster', 'committed', true],
    'death' => ['death-cluster', 'aborted', false],
    default => throw new RuntimeException('Invalid publisher scenario.'),
};

$state = fopen('php://fd/3', 'r+');
$result = fopen('php://fd/4', 'r+');
if ($state === false || $result === false) {
    throw new RuntimeException('Publisher requires parent-owned state and result descriptors.');
}

try {
    $connection = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $transport = new PdoInvalidationTransport($connection, initializeSchema: false);
    $connection->beginTransaction();
    writePublisherState($state, 'started');
    $id = $transport->publishWithinTransaction(
        $connection,
        InvalidationEvent::key($cluster, 'application', $identifier, 'worker-child'),
    );
    writePublisherState($state, 'acquired');

    if ($commit) {
        $connection->commit();
        writePublisherState($result, $id);
    } else {
        usleep(150_000);
    }
} finally {
    fclose($state);
    fclose($result);
}
