<?php

declare(strict_types=1);

use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Filesystem\Filesystem;
use Qiick\HttpBasics\Idempotency\ClaimOutcomeEnum;
use Qiick\HttpBasics\Idempotency\DatabaseIdempotencyStore;
use Qiick\HttpBasics\Idempotency\IdempotencyRecord;
use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;
use Qiick\HttpBasics\Idempotency\ReplayableResponseData;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/../Support/idempotency-helpers.php';

$setup = fgets(STDIN);

if ($setup === false) {
    throw new RuntimeException('Missing claim worker configuration.');
}

$arguments = json_decode($setup, associative: true, flags: JSON_THROW_ON_ERROR);
$container = new Container;
$container->instance('config', new ConfigRepository);
Container::setInstance($container);
$connection = (new ConnectionFactory($container))->make($arguments['connection']);
$connection->beforeExecuting(static function (string $query): void {
    if (! str_starts_with($query, 'insert into ')) {
        return;
    }

    // Let the parent contend after the lock is acquired and before the row exists.
    fwrite(STDOUT, "before insert\n");

    if (fgets(STDIN) !== "continue\n") {
        throw new RuntimeException('Claim worker did not receive the resume signal.');
    }
});

$store = new DatabaseIdempotencyStore(
    $connection,
    new Repository(new FileStore(new Filesystem, $arguments['cache_path'])),
    IdempotencyRecord::TABLE_NAME,
    $arguments['ttl'],
    $arguments['lock_ttl'],
    $arguments['stale_after'],
);
$scope = new IdempotencyScopeData($arguments['bucket'], $arguments['method'], $arguments['path']);
$now = new DateTimeImmutable($arguments['now']);
$claim = $store->claim($scope, $arguments['key'], $arguments['fingerprint'], $now, idempotencyContext());

if ($claim->outcome === ClaimOutcomeEnum::New) {
    $store->complete($claim, new ReplayableResponseData(201, [], 'winner'), $now);
}

fwrite(STDOUT, $claim->outcome->value."\n");
