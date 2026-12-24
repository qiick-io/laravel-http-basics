<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\HttpBasics\Cache\DeadlockRetryingDatabaseStore;
use Symfony\Component\Process\Process;

/**
 * Parallel requests of one client whose rate limit window has just expired. With Laravel's own
 * store MySQL rolls most of them back as deadlock victims and SQLite answers "database is locked".
 */
it('counts every parallel attempt in an expired rate limit window without an error', function (): void {
    $processes = 8;
    $rounds = 15;
    $files = new Filesystem;
    $directory = sys_get_temp_dir().'/http-basics-rate-limit-'.bin2hex(random_bytes(8));
    $files->makeDirectory($directory);
    $workers = [];

    try {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $files->put($directory.'/database.sqlite', '');
            config(['database.connections.sqlite.database' => $directory.'/database.sqlite']);
            DB::purge();
        }

        Schema::dropIfExists('cache');
        createCacheTable();
        $store = new DeadlockRetryingDatabaseStore(DB::connection(), 'cache');

        foreach (range(1, $rounds) as $round) {
            $store->putMany(["client-{$round}" => 1, "client-{$round}:timer" => 1], -10);
        }

        $arguments = json_encode([
            'connection' => DB::connection()->getConfig(),
            'store' => DeadlockRetryingDatabaseStore::class,
            'start_file' => $directory.'/start',
            'rounds' => $rounds,
            'seconds_between_rounds' => 0.1,
        ], JSON_THROW_ON_ERROR);

        foreach (range(1, $processes) as $process) {
            $worker = new Process([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', __DIR__.'/../Fixtures/database-rate-limit-worker.php', $arguments], timeout: 60);
            $worker->start();
            $workers[] = $worker;
        }

        foreach ($workers as $worker) {
            while ($worker->isRunning() && ! str_contains($worker->getOutput(), 'ready')) {
                usleep(5_000);
            }
        }

        // Renamed into place, so no worker reads a half-written time.
        $files->put($directory.'/start.tmp', (string) microtime(true));
        $files->move($directory.'/start.tmp', $directory.'/start');

        foreach ($workers as $worker) {
            $worker->wait();
            expect($worker->getOutput())->toBe("ready\n".str_repeat("counted\n", $rounds), $worker->getErrorOutput());
        }

        foreach (range(1, $rounds) as $round) {
            expect($store->get("client-{$round}"))->toBeGreaterThanOrEqual(1);
        }
    } finally {
        foreach ($workers as $worker) {
            $worker->stop();
        }

        Schema::dropIfExists('cache');
        DB::purge();
        $files->deleteDirectory($directory);
    }
});
