<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;

require __DIR__.'/../../vendor/autoload.php';

$arguments = json_decode($argv[1], associative: true, flags: JSON_THROW_ON_ERROR);
$container = new Container;
$container->instance('config', new ConfigRepository);
Container::setInstance($container);
$connection = (new ConnectionFactory($container))->make($arguments['connection']);
$limiter = new RateLimiter(new Repository(new $arguments['store']($connection, 'cache')));
$connection->getPdo();

// Every worker opens round N at the same moment.
fwrite(STDOUT, "ready\n");
$givesUpAt = microtime(true) + 30;

while (! is_file($arguments['start_file'])) {
    if (microtime(true) > $givesUpAt) {
        throw new RuntimeException('Rate limit worker did not receive the start time.');
    }

    usleep(5_000);
}

$startsAt = (float) file_get_contents($arguments['start_file']);

for ($round = 1; $round <= $arguments['rounds']; $round++) {
    usleep((int) max(0, ($startsAt + $round * $arguments['seconds_between_rounds'] - microtime(true)) * 1_000_000));

    try {
        $limiter->tooManyAttempts("client-{$round}", 100);
        $limiter->hit("client-{$round}");
        fwrite(STDOUT, "counted\n");
    } catch (Throwable $exception) {
        fwrite(STDOUT, 'error: '.$exception->getMessage()."\n");
    }
}
