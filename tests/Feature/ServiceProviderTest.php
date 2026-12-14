<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use Qiick\HttpBasics\Laravel\HttpBasicsServiceProvider;

it('merges the package defaults into the http-basics config', function (): void {
    expect(config('http-basics.migrations.load'))->toBeNull();
    expect(config('http-basics.request_id.accept_from'))->toBe('trusted_proxy');
    expect(config('http-basics.request_id.outbound.allowed_hosts'))->toBe([]);
    expect(config('http-basics.request_id.trust_wildcard_proxies'))->toBeFalse();
    expect(config('http-basics.locale.max_header_bytes'))->toBe(1024);
    expect(config('http-basics.locale.max_languages'))->toBe(20);
    expect(config('http-basics.security.csp.mode'))->toBe('enforce');
    expect(config('http-basics.security.hsts.max_age_seconds'))->toBe(0);
    expect(config('http-basics.idempotency.store'))->toBe('cache');
    expect(config('http-basics.idempotency.methods'))->toBe(['POST', 'PATCH']);
    expect(config('http-basics.idempotency.anonymous.enabled'))->toBeFalse();
    expect(config('http-basics.idempotency.lock_ttl_seconds'))->toBe(60);
    expect(config('http-basics.idempotency.max_handler_seconds'))->toBe(55);
    expect(config('http-basics.idempotency.max_response_bytes'))->toBe(1048576);
    expect(config('http-basics.idempotency.replay_header'))->toBe('Idempotent-Replayed');
});

it('publishes the idempotency migration under http-basics-migrations', function (): void {
    $paths = ServiceProvider::pathsToPublish(HttpBasicsServiceProvider::class, 'http-basics-migrations');
    expect($paths)->not->toBeEmpty();

    $source = array_key_first($paths);
    expect($source)->toBeString()
        ->and(realpath((string) $source))->toBe(realpath(
            dirname(__DIR__, 1).'/../database/migrations/2026_11_22_000001_create_idempotency_records_table.php',
        ));
});

it('publishes the frozen migration name once across a forced republish', function (): void {
    $directory = sys_get_temp_dir().'/http-basics-migrations-'.bin2hex(random_bytes(8));
    $originalPath = $this->app->databasePath();
    $previousClock = Carbon::getTestNow();
    $basename = '2026_11_22_000001_create_idempotency_records_table.php';
    $arguments = ['--provider' => HttpBasicsServiceProvider::class, '--tag' => 'http-basics-migrations'];

    try {
        $this->app->useDatabasePath($directory);
        bootProvider();

        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->artisan('vendor:publish', $arguments)->assertSuccessful();
        expect($directory.'/migrations/'.$basename)->toBeFile();

        // A later republish overwrites the same file.
        file_put_contents($directory.'/migrations/'.$basename, 'old published contents');
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->artisan('vendor:publish', $arguments + ['--force' => true])->assertSuccessful();

        expect(glob($directory.'/migrations/*.php'))->toBe([$directory.'/migrations/'.$basename])
            ->and(file_get_contents($directory.'/migrations/'.$basename))->toBe(
                file_get_contents(dirname(__DIR__, 2).'/database/migrations/'.$basename),
            );
    } finally {
        Carbon::setTestNow($previousClock);
        $this->app->useDatabasePath($originalPath);
        bootProvider();
        File::deleteDirectory($directory);
    }
});

it('loads the package migration only for the database store by default', function (array $environment, bool $shouldLoad): void {
    $migrationsPath = realpath(dirname(__DIR__, 2).'/database/migrations');

    foreach ($environment as $name => $value) {
        putenv("{$name}={$value}");
    }

    try {
        $this->refreshApplication();
        $loadedPaths = array_map(realpath(...), $this->app->make('migrator')->paths());
    } finally {
        foreach (array_keys($environment) as $name) {
            putenv($name);
        }
    }

    expect(in_array($migrationsPath, $loadedPaths, true))->toBe($shouldLoad);
})->with([
    'cache store, switch unset' => [[], false],
    'database store, switch unset' => [['HTTP_BASICS_IDEMPOTENCY_STORE' => 'database'], true],
    'cache store, switch on' => [['HTTP_BASICS_MIGRATIONS_LOAD' => 'true'], true],
    'database store, switch off' => [['HTTP_BASICS_IDEMPOTENCY_STORE' => 'database', 'HTTP_BASICS_MIGRATIONS_LOAD' => 'false'], false],
]);

it('follows a runtime config override of the switch', function (): void {
    expect(array_map(realpath(...), $this->app->make('migrator')->paths()))
        ->not->toContain(realpath(dirname(__DIR__, 2).'/database/migrations'));

    config(['http-basics.migrations.load' => true]);

    (new HttpBasicsServiceProvider($this->app))->boot();

    expect(array_map(realpath(...), $this->app->make('migrator')->paths()))
        ->toContain(realpath(dirname(__DIR__, 2).'/database/migrations'));
});

it('publishes the config source into a temporary directory outside vendor', function (): void {
    $paths = ServiceProvider::pathsToPublish(HttpBasicsServiceProvider::class, 'http-basics-config');
    expect($paths)->not->toBeEmpty();

    $source = array_key_first($paths);
    expect($source)->toBeString()
        ->and(realpath((string) $source))->toBe(realpath(dirname(__DIR__, 1).'/../config/http-basics.php'));

    $tempDir = sys_get_temp_dir().'/http-basics-config-'.uniqid('', true);
    mkdir($tempDir, 0777, true);
    $target = $tempDir.'/http-basics.php';

    // Publish into a temp dir (never into vendor/orchestra) — kills destination mutants.
    copy((string) $source, $target);

    expect($target)->toBeFile()
        ->and(str_contains((string) realpath($target), DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR))->toBeFalse()
        ->and(file_get_contents($target))->toContain("'request_id'");

    unlink($target);
    rmdir($tempDir);
});
