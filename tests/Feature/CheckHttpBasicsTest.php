<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepositoryContract;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\HttpBasics\Contracts\CredentialBucketResolverContract;
use Qiick\HttpBasics\Idempotency\HandleIdempotencyMiddleware;
use Qiick\HttpBasics\Services\IdempotencySchemaService;
use Qiick\HttpBasics\Testing\FakeCredentialBucketResolver;
use Qiick\HttpBasics\Tests\Support\FaultyCacheRepository;
use Qiick\HttpBasics\Tests\Support\UnresolvableController;

it('reports a healthy cache-backed configuration', function (): void {
    config(['cache.default' => 'array']);

    $this->artisan('http-basics:check')
        ->expectsOutput('HTTP Basics configuration and stores are ready.')
        ->assertSuccessful();
});

it('warns when Laravel cache clears can affect the idempotency store', function (?string $storeName): void {
    config(['cache.default' => 'array', 'http-basics.idempotency.cache_store' => $storeName]);

    $this->artisan('http-basics:check')
        ->expectsOutputToContain('uses the application default cache. cache:clear and optimize:clear can remove idempotency state.')
        ->assertSuccessful();
})->with([
    'implicit default' => [null],
    'explicit default' => ['array'],
]);

it('warns when keyed requests have no default idempotency bucket and keeps the check successful', function (): void {
    $this->artisan('http-basics:check')
        ->expectsOutputToContain('No idempotency bucket resolver is configured and anonymous idempotency is disabled.')
        ->assertSuccessful();
});

it('omits the missing idempotency bucket warning when a bucket source is configured', function (bool $shouldEnableAnonymous): void {
    if ($shouldEnableAnonymous) {
        config([
            'http-basics.idempotency.anonymous.enabled' => true,
            'http-basics.idempotency.anonymous.secret' => str_repeat('a', 32),
        ]);
    } else {
        $this->app->instance(CredentialBucketResolverContract::class, new FakeCredentialBucketResolver('test'));
    }

    $this->artisan('http-basics:check')
        ->doesntExpectOutputToContain('No idempotency bucket resolver is configured')
        ->assertSuccessful();
})->with([
    'anonymous buckets' => [true],
    'credential resolver' => [false],
]);

it('keeps the resolver probe advisory and omits exception details', function (): void {
    $this->app->bind(CredentialBucketResolverContract::class, static function (): never {
        throw new RuntimeException('private resolver details');
    });

    $this->artisan('http-basics:check')
        ->expectsOutput('The idempotency credential bucket resolver could not be resolved by this command.')
        ->doesntExpectOutputToContain('private resolver details')
        ->assertSuccessful();
});

it('reports each invalid key even when Artisan boots with invalid config', function (): void {
    config([
        'cache.default' => 'array',
        'http-basics.idempotency.ttl_seconds' => 0,
        'http-basics.errors.format' => 'unknown',
        'http-basics.request_id.accept_pattern' => '/[a-z0-9]+/',
    ]);

    $originalArguments = $_SERVER['argv'];
    $_SERVER['argv'] = ['artisan', '--no-ansi', '--env', 'testing', 'http-basics:check'];

    try {
        bootProvider();
    } finally {
        $_SERVER['argv'] = $originalArguments;
    }

    $this->artisan('http-basics:check')
        ->expectsOutput('http-basics.idempotency.ttl_seconds must be greater than 0.')
        ->expectsOutput('http-basics.errors.format must be fleet or problem_details.')
        ->expectsOutput('http-basics.request_id.accept_pattern must be a valid pattern anchored with \A and \z.')
        ->assertExitCode(1);
});

it('reports a boolean config key that is the string false', function (): void {
    config(['http-basics.request_id.trust_wildcard_proxies' => 'false']);

    $this->artisan('http-basics:check')
        ->expectsOutput('http-basics.request_id.trust_wildcard_proxies must be a boolean.')
        ->assertExitCode(1);
});

it('reports an optional string of the wrong type', function (): void {
    config(['http-basics.idempotency.replay_header' => 5]);

    $this->artisan('http-basics:check')
        ->expectsOutput('http-basics.idempotency.replay_header must be a string or null.')
        ->assertExitCode(1);
});

it('reports a truncated integer, a wrong-type string, and a javascript documentation URI', function (): void {
    config([
        'http-basics.locale.max_languages' => '12.9',
        'http-basics.security.x_frame_options' => ['DENY'],
        'http-basics.idempotency.documentation_url' => 'javascript:alert(1)',
    ]);

    $this->artisan('http-basics:check')
        ->expectsOutput('http-basics.security.x_frame_options must be a string.')
        ->expectsOutput('http-basics.locale.max_languages must be an integer.')
        ->expectsOutput('http-basics.idempotency.documentation_url must be an absolute https URI, or an http URI when APP_ENV is local.')
        ->assertExitCode(1);
});

it('reports both documentation URI keys when the first is not a string', function (): void {
    config([
        'http-basics.errors.problem_type_base_uri' => ['https://errors.test'],
        'http-basics.idempotency.documentation_url' => 'javascript:alert(1)',
    ]);

    $this->artisan('http-basics:check')
        ->expectsOutput('http-basics.errors.problem_type_base_uri must be an absolute https URI, or an http URI when APP_ENV is local.')
        ->expectsOutput('http-basics.idempotency.documentation_url must be an absolute https URI, or an http URI when APP_ENV is local.')
        ->assertExitCode(1);
});

it('still fails boot when the CLI arguments do not select a valid check invocation', function (array $commandArguments): void {
    config(['http-basics.errors.format' => 'unknown']);

    $originalArguments = $_SERVER['argv'];
    $_SERVER['argv'] = ['artisan', ...$commandArguments];

    try {
        expect(bootProvider(...))->toThrow(InvalidArgumentException::class, 'http-basics.errors.format must be fleet or problem_details.');
    } finally {
        $_SERVER['argv'] = $originalArguments;
    }
})->with([
    'check name is an option value' => [['--env', 'http-basics:check', 'list']],
    'unknown option prevents command selection' => [['--unknown', 'http-basics:check']],
]);

it('warns when the idempotency cache shares nothing between requests', function (string $driver, string $environment): void {
    $this->app->detectEnvironment(static fn (): string => $environment);
    config(['cache.stores.unshared' => ['driver' => $driver], 'http-basics.idempotency.cache_store' => 'unshared']);

    $this->artisan('http-basics:check')
        ->expectsOutput("http-basics.idempotency.cache_store (unshared) uses the {$driver} driver, which shares no locks or records between requests. Keyed requests can run twice or answer 503. Use a shared store such as redis or database.")
        ->assertSuccessful();
})->with([
    'array in production' => ['array', 'production'],
    'null in production' => ['null', 'production'],
    'null in tests' => ['null', 'testing'],
]);

it('does not warn about a shared cache store, or about the array store in tests', function (string $driver, string $environment): void {
    $this->app->detectEnvironment(static fn (): string => $environment);
    config([
        'cache.stores.shared' => ['driver' => $driver, 'path' => sys_get_temp_dir()],
        'http-basics.idempotency.cache_store' => 'shared',
    ]);

    $this->artisan('http-basics:check')
        ->doesntExpectOutputToContain('shares no locks')
        ->doesntExpectOutputToContain('uses the application default cache')
        ->assertSuccessful();
})->with([
    'file in production' => ['file', 'production'],
    'array in tests' => ['array', 'testing'],
]);

it('lists routes whose method the idempotency middleware ignores', function (): void {
    // As in an app, the alias reaches the router only when something resolves the HTTP kernel.
    $this->app->resolving(HttpKernel::class, static fn () => Route::aliasMiddleware('idempotent', HandleIdempotencyMiddleware::class));
    Route::middlewareGroup('writes', ['idempotent:optional']);
    $action = static fn (): string => 'done';
    Route::delete('/unresolvable', [UnresolvableController::class, 'destroy'])->middleware(HandleIdempotencyMiddleware::class);
    Route::put('/plain', $action);
    Route::match(['GET', 'POST', 'PUT'], '/direct', $action)->middleware(HandleIdempotencyMiddleware::class.':replayable=false');
    Route::delete('/grouped', $action)->middleware('writes');
    Route::match(['GET', 'OPTIONS', 'PATCH'], '/handled', $action)->middleware(HandleIdempotencyMiddleware::class);

    $this->artisan('http-basics:check')
        ->expectsOutput('The idempotency middleware does nothing on these routes, because http-basics.idempotency.methods does not list their method: PUT direct, DELETE grouped.')
        ->assertSuccessful();
});

it('reports no ignored routes when every method is handled or the list is invalid', function (mixed $methods, int $exitCode): void {
    config(['http-basics.idempotency.methods' => $methods]);
    Route::put('/direct', static fn (): string => 'done')->middleware(HandleIdempotencyMiddleware::class);

    $this->artisan('http-basics:check')
        ->doesntExpectOutputToContain('does nothing on these routes')
        ->assertExitCode($exitCode);
})->with([
    'PUT is handled' => [['POST', 'put'], 0],
    'invalid list' => [[], 1],
]);

it('identifies a configured cache store that resolves but cannot be read', function (): void {
    $cache = new FaultyCacheRepository(new ArrayStore);
    $cache->isGetThrowing = true;
    Cache::extend('check-offline', fn (): FaultyCacheRepository => $cache);
    config([
        'cache.stores.check-offline' => ['driver' => 'check-offline'],
        'http-basics.idempotency.cache_store' => 'check-offline',
    ]);

    $this->artisan('http-basics:check')
        ->expectsOutput('http-basics.idempotency.cache_store (check-offline) is unreachable.')
        ->assertExitCode(1);
});

it('requires an Illuminate cache repository with a lock-capable store', function (bool $isIlluminateRepository): void {
    $factory = Mockery::mock(CacheFactory::class);
    $repository = $isIlluminateRepository
        ? new Repository(Mockery::mock(Store::class))
        : Mockery::mock(CacheRepositoryContract::class);
    $factory->expects('store')->with(null)->andReturn($repository);
    $this->app->instance(CacheFactory::class, $factory);

    $this->artisan('http-basics:check')
        ->expectsOutput('http-basics.idempotency.cache_store (default) must be an Illuminate cache repository with atomic locks.')
        ->assertExitCode(1);
})->with([true, false]);

it('uses a namespaced UUID for the read-only cache probe', function (): void {
    $cache = Mockery::mock(ArrayStore::class)->makePartial();
    $cache->expects('get')->with(Mockery::on(static fn (string $key): bool => Str::startsWith($key, 'http-basics:check:')
        && Str::isUuid(Str::after($key, 'http-basics:check:'))))->andReturnNull();
    Cache::extend('probe-store', fn (): Repository => new Repository($cache));
    config([
        'cache.stores.probe-store' => ['driver' => 'probe-store'],
        'http-basics.idempotency.cache_store' => 'probe-store',
    ]);

    $this->artisan('http-basics:check')->assertSuccessful();
});

it('keeps cache diagnostics on one line', function (): void {
    config(['http-basics.idempotency.cache_store' => "missing\r\nstore"]);

    $this->artisan('http-basics:check')
        ->expectsOutput('http-basics.idempotency.cache_store (missing  store) is unreachable.')
        ->assertExitCode(1);
});

it('checks the database connection and the fixed table', function (): void {
    config([
        'cache.default' => 'array',
        'database.connections.check-database' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'http-basics.idempotency.store' => 'database',
        'http-basics.idempotency.database.connection' => 'check-database',
        'http-basics.idempotency.database.table' => 'custom_idempotency_records',
    ]);

    $this->artisan('http-basics:check')
        ->expectsOutputToContain('Table [idempotency_records] is missing')
        ->assertExitCode(1);

    Schema::connection('check-database')->create('idempotency_records', static function (Blueprint $table): void {
        $table->id();
    });

    $this->artisan('http-basics:check')
        ->expectsOutputToContain('Column [idempotency_records.public_id] is missing')
        ->assertFailed();
});

it('reports an unreachable configured idempotency connection', function (): void {
    config([
        'cache.default' => 'array',
        'http-basics.idempotency.store' => 'database',
        'http-basics.idempotency.database.connection' => 'unknown-database',
    ]);

    $this->artisan('http-basics:check')
        ->expectsOutput('idempotency table (unknown-database.idempotency_records) is unreachable.')
        ->assertFailed();
});

it('checks explicitly enabled database migrations even with a cache-backed store', function (): void {
    config(['cache.default' => 'array', 'http-basics.idempotency.store' => 'cache', 'http-basics.migrations.load' => true]);

    $this->artisan('http-basics:check')
        ->expectsOutputToContain('Table [idempotency_records] is missing')
        ->assertFailed();
});

it('rejects the live beta.2 schema and passes once recreated from the current migration', function (): void {
    config(['cache.default' => 'array', 'http-basics.idempotency.store' => 'database']);
    $beta = require __DIR__.'/../Fixtures/beta-idempotency-records.php';
    $current = require __DIR__.'/../../database/migrations/2026_11_22_000001_create_idempotency_records_table.php';
    $beta->up();

    try {
        $check = $this->artisan('http-basics:check')
            ->expectsOutputToContain('Column [idempotency_records.created_at] must be NOT NULL')
            ->expectsOutputToContain('Missing index on [idempotency_records (organisation_id)]')
            ->expectsOutputToContain('Column [idempotency_records.is_v2_key_hash] is missing')
            ->expectsOutputToContain('Missing index on [idempotency_records (bucket, is_v2_key_hash, expires_at)]')
            ->expectsOutputToContain('Column [idempotency_records.key_hash_algorithm] belongs to an obsolete schema')
            ->expectsOutputToContain('UPGRADING.md (Upgrading from a beta)');

        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            $check->expectsOutputToContain('Column [idempotency_records.key_hash] must use varchar(255)');
        }

        $check->assertFailed()->run();
    } finally {
        $beta->down();
    }

    $current->up();

    try {
        $this->artisan('http-basics:check')->assertSuccessful();
    } finally {
        $current->down();
    }
});

it('requires the current primary and unique keys and the correct column types', function (): void {
    config(['cache.default' => 'array', 'http-basics.idempotency.store' => 'database']);
    Schema::create('idempotency_records', static function (Blueprint $table): void {
        $table->string('id');
        $table->integer('bucket');
        $table->string('key_hash');
        $table->boolean('is_v2_key_hash')->default(true);
        $table->index(['bucket', 'key_hash']);
    });

    try {
        $this->artisan('http-basics:check')
            ->expectsOutputToContain('Column [idempotency_records.bucket] must use varchar(255)')
            ->expectsOutputToContain('Column [idempotency_records.bucket] must allow NULL')
            ->expectsOutputToContain('Column [idempotency_records.is_v2_key_hash] must be generated and stored')
            ->expectsOutputToContain('Missing primary on [idempotency_records (id)]')
            ->expectsOutputToContain('Missing unique on [idempotency_records (bucket, key_hash)]')
            ->assertFailed();
    } finally {
        Schema::drop('idempotency_records');
    }
})->group('schema-validation');

it('recognises JSON from the selected schema metadata and writer', function (string $driver, string $metadataType, ?array $checkedColumns, array $expectedProblems): void {
    $query = Mockery::mock(QueryBuilder::class);
    $query->expects('useWritePdo')->andReturnSelf();
    $query->expects('exists')->andReturnFalse();

    $connection = Mockery::mock(Connection::class);
    $connection->allows('getDriverName')->andReturn($driver);
    $connection->expects('table')->with('idempotency_records')->andReturn($query);

    if ($checkedColumns === null) {
        $connection->shouldNotReceive('selectFromWriteConnection');
    } else {
        $connection->expects('getTablePrefix')->andReturn('product_');
        $connection->expects('selectFromWriteConnection')
            ->with(Mockery::type('string'), ['product_idempotency_records'])
            ->andReturn($checkedColumns);
    }

    $schema = Mockery::mock(SchemaBuilder::class);
    $schema->allows('getConnection')->andReturn($connection);
    $schema->expects('getColumns')->with('idempotency_records')->andReturn([
        ['name' => 'metadata', 'type' => $metadataType, 'nullable' => true, 'collation' => null],
    ]);
    $schema->expects('getIndexes')->with('idempotency_records')->andReturn([]);

    $problems = (new IdempotencySchemaService)->problems($schema);

    expect(array_values(array_filter($problems, static fn (string $problem): bool => str_contains($problem, '[idempotency_records.metadata]'))))
        ->toBe($expectedProblems);
})->with([
    'legacy MariaDB JSON' => ['mariadb', 'longtext', [(object) ['column_name' => 'metadata'], (object) ['column_name' => 'other_metadata']], []],
    'legacy MariaDB plain longtext' => ['mariadb', 'longtext', [], ['Column [idempotency_records.metadata] must use json; found longtext.']],
    'current MariaDB JSON' => ['mariadb', 'json', null, []],
    'non-MariaDB longtext' => ['mysql', 'longtext', null, ['Column [idempotency_records.metadata] must use json; found longtext.']],
]);

it('rejects a case-insensitive bucket collation and checks that rows can be read from the writer', function (): void {
    config([
        'cache.default' => 'array',
        'database.connections.check-database' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'http-basics.idempotency.store' => 'database',
        'http-basics.idempotency.database.connection' => 'check-database',
    ]);
    Schema::connection('check-database')->create('idempotency_records', static function (Blueprint $table): void {
        $table->string('bucket')->nullable()->collation('nocase');
    });

    $this->artisan('http-basics:check')
        ->expectsOutputToContain('Column [idempotency_records.bucket] must use a case-exact collation')
        ->assertFailed();

    DB::connection('check-database')->beforeExecuting(static function (string $query): void {
        if (str_starts_with($query, 'select exists(')) {
            throw new RuntimeException('SELECT on idempotency_records denied');
        }
    });

    $this->artisan('http-basics:check')
        ->expectsOutput('idempotency table (check-database.idempotency_records) is unreachable.')
        ->assertFailed();
});

it('reports when archive checks need a PHP extension missing from the runtime', function (): void {
    config(['cache.default' => 'array']);
    $check = $this->artisan('http-basics:check');
    $message = 'PHP ext-zip is unavailable. Upload contexts with an archive expansion limit require it.';

    if (extension_loaded('zip')) {
        $check->doesntExpectOutput($message);
    } else {
        $check->expectsOutput($message);
    }

    $check->assertSuccessful();
});
