<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Adapter\AdapterValueNormalizer;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheOptions;
use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration;
use Infocyph\CacheLayer\Support\RedisConnection;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Runtime;
use Infocyph\Runwire\Server;
use Infocyph\Runwire\Supervisor\WorkerContext;

$arguments = $argv ?? [];
foreach (array_slice($arguments, 1) as $argument) {
    if (preg_match('/^[0-9]{1,5}$/D', $argument) !== 1) {
        throw new InvalidArgumentException('Resource workload arguments must be decimal integers.');
    }
}
$httpPort = (int) ($arguments[1] ?? 0);
$redisPort = (int) ($arguments[2] ?? 0);
$workers = (int) ($arguments[3] ?? 0);
if ($httpPort < 1_024 || $httpPort > 65_535 || $redisPort < 1 || $redisPort > 65_535 || $workers < 1 || $workers > 16) {
    throw new InvalidArgumentException('Provide loopback HTTP and Redis ports and between 1 and 16 workers.');
}

$namespace = 'runwire-http-resource-' . bin2hex(random_bytes(8));
$server = Server::http("127.0.0.1:{$httpPort}", static function (): void {
    throw new LogicException('The resource workload requires a Runwire worker-owned handler.');
})->withWorkers($workers)->withWorkerHandlerFactory(
    static function (WorkerContext $worker) use ($namespace, $redisPort): Closure {
        $client = RedisConnection::connect("redis://127.0.0.1:{$redisPort}");
        $connection = AdapterValueNormalizer::intOrZero($client->rawCommand('CLIENT', 'ID'));
        if ($connection < 1) {
            throw new RuntimeException('Unable to identify the worker connection.');
        }

        $cache = Cache::redis($namespace . '-' . $worker->slot, client: $client, options: new CacheOptions(failOpen: false));
        $value = ['state' => 'ready', 'data' => str_repeat('x', 240)];
        $keys = array_map(static fn(int $index): string => 'item-' . $index, range(0, 63));
        if (!$cache->setMultiple(array_fill_keys($keys, $value), 600)
            || !$cache->setTagged('report', 'current', ['reports'], 600)) {
            throw new RuntimeException('Unable to seed the worker resource workload.');
        }
        $groups = array_chunk($keys, 8);
        register_shutdown_function(static fn(): bool => $cache->clear());

        return static function (HttpRequest $request, ResponseWriterInterface $writer) use (
            $cache,
            $worker,
            $connection,
            $groups,
            $value,
        ): void {
            if ($request->target === '/ready') {
                $writer->end('ready');

                return;
            }
            if (preg_match('~^/request/([0-9]{1,9})$~D', $request->target, $match) !== 1) {
                throw new RuntimeException('Unexpected resource workload request.');
            }

            $index = (int) $match[1];
            RunwireIntegration::share($request->context, null, static function () use ($cache, $groups, $value, $index): void {
                $requested = $groups[$index % count($groups)];
                if (iterator_to_array($cache->getMultiple($requested)) !== array_fill_keys($requested, $value)
                    || $cache->get('report') !== 'current') {
                    throw new RuntimeException('The HTTP cache read returned an unexpected result.');
                }

                $produce = static fn(int $number): int => $number + 1;
                if (memoize($produce, [$index]) !== $index + 1 || memoize($produce, [$index]) !== $index + 1) {
                    throw new RuntimeException('The Runwire request memo returned an unexpected result.');
                }

                if ($index % 8 === 0) {
                    $item = $cache->getItem('recent')->set($index)->expiresAfter(30);
                    if (!$cache->saveDeferred($item) || !$cache->commit() || $cache->get('recent') !== $index) {
                        throw new RuntimeException('The HTTP deferred write did not commit.');
                    }
                }
            }, runtime: $request->context->runtime());

            $writer->end($index . ':' . $worker->slot . ':' . $connection . ':' . memory_get_peak_usage(true));
        };
    },
);

Runtime::create()->listen($server)->run();
