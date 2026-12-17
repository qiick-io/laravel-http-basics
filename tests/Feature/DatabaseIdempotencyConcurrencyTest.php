<?php

declare(strict_types=1);

use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\HttpBasics\Idempotency\ClaimOutcomeEnum;
use Qiick\HttpBasics\Idempotency\DatabaseIdempotencyStore;
use Qiick\HttpBasics\Idempotency\IdempotencyRecord;
use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

it('allows one database claim when two PHP processes contend for a new key', function (): void {
    $files = new Filesystem;
    $directory = sys_get_temp_dir().'/http-basics-claim-'.bin2hex(random_bytes(8));
    $files->makeDirectory($directory);

    $input = new InputStream;
    // Keep PHP diagnostics on stderr so stdout carries only the worker protocol.
    $worker = new Process(
        [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', __DIR__.'/../Fixtures/database-idempotency-claim-worker.php'],
        input: $input,
        timeout: 20,
    );
    $migration = require __DIR__.'/../../database/migrations/2026_11_22_000001_create_idempotency_records_table.php';
    $hasMigrated = false;

    try {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $database = $directory.'/database.sqlite';
            $files->put($database, '');
            config(['database.connections.sqlite.database' => $database]);
            DB::purge();
        }

        $migration->down();
        $migration->up();
        $hasMigrated = true;

        $connection = DB::connection();
        $lockTtl = 60;
        $staleAfter = 60;
        $ttl = 3600;
        $scope = new IdempotencyScopeData('test:concurrent', 'POST', '/api/items');
        $key = (string) Str::uuid();
        $fingerprint = 'v2:sha256:'.hash('sha256', 'concurrent claim');
        $now = new DateTimeImmutable('2026-12-01T12:00:00+00:00');
        $cachePath = $directory.'/cache';
        $store = new DatabaseIdempotencyStore(
            $connection,
            new Repository(new FileStore($files, $cachePath)),
            IdempotencyRecord::TABLE_NAME,
            $ttl,
            $lockTtl,
            $staleAfter,
        );

        $input->write(json_encode([
            'connection' => $connection->getConfig(),
            'cache_path' => $cachePath,
            'bucket' => $scope->bucket,
            'method' => $scope->method,
            'path' => $scope->path,
            'key' => $key,
            'fingerprint' => $fingerprint,
            'now' => $now->format(DATE_ATOM),
            'ttl' => $ttl,
            'lock_ttl' => $lockTtl,
            'stale_after' => $staleAfter,
        ], JSON_THROW_ON_ERROR)."\n");
        $worker->start();
        $stdout = '';

        foreach ($worker->getIterator(Process::ITER_KEEP_OUTPUT | Process::ITER_SKIP_ERR) as $output) {
            $stdout .= $output;

            if (str_contains($stdout, "before insert\n")) {
                break;
            }
        }

        expect($stdout)->toBe("before insert\n", $worker->getErrorOutput());

        // The worker has the lock and has yet to insert. This claim cannot see
        // a row and must still lose the race.
        expect($connection->table(IdempotencyRecord::TABLE_NAME)->count())->toBe(0)
            ->and($store->claim($scope, $key, $fingerprint, $now, idempotencyContext())->outcome)
            ->toBe(ClaimOutcomeEnum::Conflict);

        $input->write("continue\n");
        $input->close();
        $worker->wait();
        expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput())
            ->and($worker->getOutput())->toBe("before insert\nnew\n");

        $replay = $store->claim($scope, $key, $fingerprint, $now, idempotencyContext());
        expect($connection->table(IdempotencyRecord::TABLE_NAME)->count())->toBe(1)
            ->and($replay->outcome)->toBe(ClaimOutcomeEnum::Replay)
            ->and($replay->replay?->body)->toBe('winner');
    } finally {
        $input->close();
        $worker->stop();

        if ($hasMigrated) {
            $migration->down();
        }

        DB::purge();
        $files->deleteDirectory($directory);
    }
});
