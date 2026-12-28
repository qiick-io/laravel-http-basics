<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\HttpBasics\Contracts\CredentialBucketResolverContract;
use Qiick\HttpBasics\Contracts\IdempotencyStoreContract;
use Qiick\HttpBasics\Erasure\HttpBasicsEraser;
use Qiick\HttpBasics\Export\HttpBasicsExporter;
use Qiick\HttpBasics\Idempotency\ClaimOutcomeEnum;
use Qiick\HttpBasics\Idempotency\HandleIdempotencyMiddleware;
use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;
use Qiick\HttpBasics\Testing\FakeCredentialBucketResolver;

beforeEach(function (): void {
    config(['http-basics.idempotency.cache_store' => 'array']);
    $this->app->instance(CredentialBucketResolverContract::class, new FakeCredentialBucketResolver('account:42'));
});

afterEach(function (): void {
    if (config('http-basics.idempotency.store') === 'database') {
        Schema::dropIfExists('idempotency_records');
    }
});

function configurePreReleaseDatabase(): void
{
    config(['http-basics.idempotency.store' => 'database']);
    Schema::dropIfExists('idempotency_records');
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_22_000001_create_idempotency_records_table.php';
    $migration->up();
}

it('preserves replay records in a dedicated store when the default cache is cleared', function (): void {
    config([
        'cache.default' => 'array',
        'cache.stores.idempotency' => ['driver' => 'array'],
        'http-basics.idempotency.cache_store' => 'idempotency',
    ]);
    $runs = 0;
    Route::post('/api/pre-release', function () use (&$runs) {
        return response()->json(['run' => ++$runs], 201);
    })->middleware(HandleIdempotencyMiddleware::class);
    $headers = ['Idempotency-Key' => (string) Str::uuid()];

    $this->postJson('/api/pre-release', [], $headers)->assertCreated();
    Cache::store('array')->put('deploy-test', true);
    $this->artisan('cache:clear')->assertSuccessful();
    expect(Cache::store('array')->has('deploy-test'))->toBeFalse();

    $this->postJson('/api/pre-release', [], $headers)->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('run', 1);
    expect($runs)->toBe(1);
});

it('fails closed independently on unknown row versions and body encodings', function (array $columns): void {
    configurePreReleaseDatabase();
    $runs = 0;
    Route::post('/api/pre-release', function () use (&$runs) {
        return response()->json(['run' => ++$runs], 201);
    })->middleware(HandleIdempotencyMiddleware::class);
    $headers = ['Idempotency-Key' => (string) Str::uuid()];

    $this->postJson('/api/pre-release', [], $headers)->assertCreated();
    DB::table('idempotency_records')->update($columns);
    $this->postJson('/api/pre-release', [], $headers)
        ->assertConflict()->assertJsonPath('error', 'idempotency_not_replayable');

    expect($runs)->toBe(1);

    // After retention, reusing the key must replace the old format as well as its payload.
    DB::table('idempotency_records')->update(['expires_at' => '2000-01-01 00:00:00']);
    $this->postJson('/api/pre-release', [], $headers)->assertCreated()->assertJsonPath('run', 2);
    $this->postJson('/api/pre-release', [], $headers)->assertCreated()->assertJsonPath('run', 2)
        ->assertHeader('Idempotent-Replayed', 'true');
})->with([
    'version' => [['schema_version' => 3]],
    'headers that are not valid base64' => [['schema_version' => 2]],
    'encoding' => [['body_encoding' => 'gzip']],
    'body that is not valid base64' => [['body_encoding' => 'base64']],
]);

it('uses the immutable organisation id to isolate claims and replays', function (string $store): void {
    if ($store === 'database') {
        configurePreReleaseDatabase();
    }

    $organisationId = '';
    Route::matched(function ($event) use (&$organisationId): void {
        $event->request->attributes->set(HandleIdempotencyMiddleware::ORGANISATION_ID_ATTRIBUTE, $organisationId);
    });
    Route::post('/api/pre-release', fn (Request $request) => response()->json([
        'organisation' => strtolower($request->attributes->getString(HandleIdempotencyMiddleware::ORGANISATION_ID_ATTRIBUTE)),
    ], 201))->middleware(HandleIdempotencyMiddleware::class);
    $headers = ['Idempotency-Key' => (string) Str::uuid()];
    $firstId = (string) Str::uuid();
    $secondId = (string) Str::uuid();

    $organisationId = $firstId;
    $this->postJson('/api/pre-release', [], $headers)->assertCreated()->assertJsonPath('organisation', $firstId);
    $organisationId = $secondId;
    $this->postJson('/api/pre-release', [], $headers)->assertCreated()->assertJsonPath('organisation', $secondId)
        ->assertHeaderMissing('Idempotent-Replayed');
    $organisationId = strtoupper($firstId);
    $this->postJson('/api/pre-release', [], $headers)->assertCreated()->assertJsonPath('organisation', $firstId)
        ->assertHeader('Idempotent-Replayed', 'true');
})->with(['cache', 'database']);

it('exports and erases just the configured user model when principal ids overlap', function (string $modelSetting): void {
    configurePreReleaseDatabase();
    config([$modelSetting => GenericUser::class]);
    Route::post('/api/pre-release', fn () => response()->json([], 201))->middleware(HandleIdempotencyMiddleware::class);

    $this->actingAs(new GenericUser(['id' => 42]));
    $this->postJson('/api/pre-release', [], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $otherPrincipal = new class(['id' => 42]) extends GenericUser {};
    $this->actingAs($otherPrincipal);
    $this->app->instance(CredentialBucketResolverContract::class, new FakeCredentialBucketResolver('other-principal:42'));
    $this->postJson('/api/pre-release', [], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    $publicId = (string) Str::uuid();
    $rows = app(HttpBasicsExporter::class)->export('42', $publicId)['idempotency_records']['rows'];
    expect(array_column($rows, 'bucket'))->toBe(['account:42'])
        ->and(app(HttpBasicsEraser::class)->erase('42', $publicId, HttpBasicsEraser::DELETE)->changed())->toBe(1);
    $tombstone = DB::table('idempotency_records')->whereNull('bucket')->sole();
    expect($tombstone->key_hash)->toStartWith('v2:tombstone:hmac-sha256:')
        ->and((bool) $tombstone->is_v2_key_hash)->toBeFalse()
        ->and((array) $tombstone)->not->toHaveKey('key_hash_algorithm')
        ->and((array) $tombstone)->not->toHaveKey('fingerprint_algorithm')
        ->and((array) $tombstone)->not->toHaveKey('bucket_version')
        ->and(DB::table('idempotency_records')->where('bucket', 'other-principal:42')->value('status_code'))->toBe(201);
})->with([
    'explicit subject model' => ['http-basics.idempotency.database.subject_model'],
    'default Laravel users provider' => ['auth.providers.users.model'],
]);

it('seals successful responses whose representation cannot be replayed', function (string $format, int $status): void {
    $runs = 0;
    $route = Route::post('/api/pre-release', function () use (&$runs, $format) {
        $runs++;

        return match ($format) {
            'cookie' => response()->json(['run' => $runs], 201)->cookie('test-cookie', 'private'),
            'redirect' => redirect('/done', 303),
            default => response()->json(['private' => 'first response'], 201),
        };
    });
    $route->middleware(HandleIdempotencyMiddleware::class.($format === 'route' ? ':replayable=false' : ''));
    $key = (string) Str::uuid();
    $headers = ['Idempotency-Key' => $key];

    $this->postJson('/api/pre-release', [], $headers)->assertStatus($status);
    $this->postJson('/api/pre-release', [], $headers)->assertConflict()->assertJsonPath('error', 'idempotency_not_replayable');
    expect($runs)->toBe(1);
    $record = Cache::store('array')->get('http-basics:v1:account:42:'.hash('sha256', $key));
    expect($record['body'] ?? null)->toBeNull()->and($record['headers'] ?? [])->toBe([]);
})->with([
    'cookie' => ['cookie', 201],
    'redirect' => ['redirect', 303],
    'secrets route' => ['route', 201],
]);

it('retains the response body and allowed headers in the default replay cache until expiry', function (): void {
    config(['http-basics.idempotency.ttl_seconds' => 90]);
    Route::post('/api/pre-release', fn () => response()->json(['reference' => 'value'], 201)
        ->header('Content-Language', 'en'))->middleware(HandleIdempotencyMiddleware::class);
    $key = (string) Str::uuid();

    $this->freezeTime(function () use ($key): void {
        $this->postJson('/api/pre-release', [], ['Idempotency-Key' => $key])->assertCreated();
        $cacheKey = 'http-basics:v1:account:42:'.hash('sha256', $key);
        $cache = Cache::store('array');

        expect($cache->get($cacheKey))->body->toBe('{"reference":"value"}')
            ->headers->toHaveKey('content-language', 'en');
        $this->travel(91)->seconds();
        expect($cache->get($cacheKey))->toBeNull();
    });
});

it('creates the format index for new claims and verifies the SQLite query plan', function (): void {
    configurePreReleaseDatabase();
    expect(Schema::hasIndex('idempotency_records', ['bucket', 'is_v2_key_hash', 'expires_at']))->toBeTrue();

    if (DB::connection()->getDriverName() !== 'sqlite') {
        return;
    }

    $guardQuery = null;
    DB::listen(function (QueryExecuted $query) use (&$guardQuery): void {
        if (str_starts_with($query->sql, 'select exists') && str_contains($query->sql, 'expires_at')) {
            $guardQuery ??= $query;
        }
    });
    Route::post('/api/pre-release', fn () => response()->json([], 201))->middleware(HandleIdempotencyMiddleware::class);
    $this->postJson('/api/pre-release', [], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    expect($guardQuery)->toBeInstanceOf(QueryExecuted::class);
    $details = array_column(DB::select('EXPLAIN QUERY PLAN '.$guardQuery->sql, $guardQuery->bindings), 'detail');
    expect(implode("\n", $details))->toContain('bucket=? AND is_v2_key_hash=? AND expires_at>?');
});

it('writes and reads all database timestamps in UTC under a non-UTC app timezone', function (): void {
    configurePreReleaseDatabase();
    config(['app.timezone' => 'Europe/Rome']);
    $previousTimezone = date_default_timezone_get();
    date_default_timezone_set('Europe/Rome');

    try {
        $now = new DateTimeImmutable('2026-07-12 14:15:16');
        $store = app(IdempotencyStoreContract::class);
        $scope = new IdempotencyScopeData('account:42', 'POST', '/api/pre-release');
        $claim = $store->claim($scope, 'key', 'request-fingerprint', $now, idempotencyContext());
        $store->sealUnreplayable($claim, $now->modify('+3 seconds'));

        expect((array) DB::table('idempotency_records')->sole())->toMatchArray([
            'created_at' => '2026-07-12 12:15:16',
            'updated_at' => '2026-07-12 12:15:19',
            'completed_at' => '2026-07-12 12:15:19',
            'expires_at' => '2026-07-13 12:15:19',
        ]);
        expect($store->claim($scope, 'key', 'request-fingerprint', $now->modify('+1 day'), idempotencyContext())->outcome)
            ->toBe(ClaimOutcomeEnum::NotReplayable);
    } finally {
        date_default_timezone_set($previousTimezone);
    }
});

it('replays the same parsed multipart fields and refuses changed fields', function (): void {
    config(['http-basics.idempotency.require_json' => false]);
    Route::post('/api/pre-release', static fn (Request $request) => response()->json([
        'quantity' => $request->input('quantity'),
    ], 201))->middleware(HandleIdempotencyMiddleware::class);
    $headers = ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'multipart/form-data; boundary=example'];

    $this->post('/api/pre-release', ['quantity' => '1'], $headers)->assertCreated()->assertJsonPath('quantity', '1');
    $this->post('/api/pre-release', ['quantity' => '1'], array_replace($headers, ['Content-Type' => 'multipart/form-data; boundary=different']))
        ->assertCreated()->assertJsonPath('quantity', '1')->assertHeader('Idempotent-Replayed', 'true');
    $this->post('/api/pre-release', ['quantity' => '2'], $headers)
        ->assertUnprocessable()->assertJsonPath('error', 'idempotency_payload_mismatch');
});

it('preserves the rc.1 replay identity for ordered multipart fields and uploads', function (): void {
    config(['http-basics.idempotency.require_json' => false]);
    Route::post('/api/pre-release', static fn () => response()->json(['accepted' => true], 201))
        ->middleware(HandleIdempotencyMiddleware::class);
    $headers = ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'multipart/form-data; boundary=example'];
    $fields = ['item' => 'book', 'quantity' => '1'];
    $files = [
        'invoice' => UploadedFile::fake()->createWithContent('invoice.txt', 'invoice'),
        'receipt' => UploadedFile::fake()->createWithContent('receipt.txt', 'receipt'),
    ];

    $this->post('/api/pre-release', $fields + ['files' => $files], $headers)->assertCreated();
    $this->post('/api/pre-release', $fields + ['files' => $files], $headers)
        ->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
    $this->post('/api/pre-release', array_reverse($fields) + ['files' => $files], $headers)
        ->assertUnprocessable()->assertJsonPath('error', 'idempotency_payload_mismatch');
    $this->post('/api/pre-release', $fields + ['files' => array_reverse($files)], $headers)
        ->assertUnprocessable()->assertJsonPath('error', 'idempotency_payload_mismatch');
});

it('uses form-encoded body bytes for replay identity when JSON is optional', function (): void {
    config(['http-basics.idempotency.require_json' => false]);
    Route::post('/api/pre-release', static fn (Request $request) => response()->json([
        'quantity' => $request->input('quantity'),
    ], 201))->middleware(HandleIdempotencyMiddleware::class);

    $server = ['HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid(), 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
    $submit = fn (string $quantity) => $this->call('POST', '/api/pre-release', ['quantity' => $quantity], server: $server, content: 'quantity='.$quantity);

    $submit('1')->assertCreated()->assertJsonPath('quantity', '1');
    $submit('1')->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('quantity', '1');
    $submit('2')->assertUnprocessable()->assertJsonPath('error', 'idempotency_payload_mismatch');
});

it('includes multipart file contents in replay identity without using temporary paths', function (): void {
    config(['http-basics.idempotency.require_json' => false]);
    Route::post('/api/pre-release', static fn () => response()->json(['accepted' => true], 201))
        ->middleware(HandleIdempotencyMiddleware::class);
    $headers = ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'multipart/form-data; boundary=example'];
    $submit = fn (string $content) => $this->post('/api/pre-release', [
        'attachments' => ['receipt' => UploadedFile::fake()->createWithContent('receipt.txt', $content)],
    ], $headers);

    $submit('paid')->assertCreated();
    $submit('paid')->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
    $submit('void')->assertUnprocessable()->assertJsonPath('error', 'idempotency_payload_mismatch');
});

it('compares raw non-JSON bytes when there are no parsed fields', function (): void {
    config(['http-basics.idempotency.require_json' => false]);
    Route::post('/api/pre-release', static fn () => response()->json([], 201))
        ->middleware(HandleIdempotencyMiddleware::class);
    $server = ['HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid(), 'CONTENT_TYPE' => 'text/plain'];
    $submit = fn (string $content) => $this->call('POST', '/api/pre-release', server: $server, content: $content);

    $submit('first')->assertCreated();
    $submit('first')->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
    $submit('second')->assertUnprocessable()->assertJsonPath('error', 'idempotency_payload_mismatch');
});

it('bounds multipart fingerprinting by the aggregate upload size', function (): void {
    config(['http-basics.idempotency.require_json' => false, 'http-basics.idempotency.max_body_bytes' => 10]);
    Route::post('/api/pre-release', static fn () => response()->json([], 201))
        ->middleware(HandleIdempotencyMiddleware::class);
    $headers = ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'multipart/form-data; boundary=example'];

    $this->post('/api/pre-release', [
        'first' => UploadedFile::fake()->createWithContent('first.txt', '12345'),
        'second' => UploadedFile::fake()->createWithContent('second.txt', '67890'),
    ], $headers)->assertCreated();

    $this->post('/api/pre-release', [
        'first' => UploadedFile::fake()->createWithContent('first.txt', '12345'),
        'second' => UploadedFile::fake()->createWithContent('second.txt', '678901'),
    ], $headers)->assertStatus(413);
});

it('refuses incomplete uploads before claiming the idempotency key', function (): void {
    config(['http-basics.idempotency.require_json' => false]);
    Route::post('/api/pre-release', static fn () => response()->json([], 201))
        ->middleware(HandleIdempotencyMiddleware::class);
    $headers = ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'multipart/form-data; boundary=example'];

    $this->post('/api/pre-release', [
        'file' => new UploadedFile('', 'receipt.txt', 'text/plain', UPLOAD_ERR_PARTIAL, true),
    ], $headers)->assertUnprocessable()->assertJsonPath('error', 'validation_failed');

    $this->post('/api/pre-release', [
        'file' => UploadedFile::fake()->createWithContent('receipt.txt', 'complete'),
    ], $headers)->assertCreated();
});

it('applies required mode when configured methods use lowercase HTTP tokens', function (): void {
    config(['http-basics.idempotency.methods' => ['post']]);
    bootProvider();
    Route::post('/api/pre-release', static fn () => response()->json([], 201))
        ->middleware(HandleIdempotencyMiddleware::class.':required');

    $this->postJson('/api/pre-release')->assertBadRequest()->assertJsonPath('error', 'idempotency_key_required');
    $this->postJson('/api/pre-release', [], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
});

it('rejects a keyed path longer than the storage column before claiming it', function (): void {
    configurePreReleaseDatabase();
    Route::post('/{path}', static fn () => response()->json([], 201))
        ->middleware(HandleIdempotencyMiddleware::class.':required');

    $this->postJson('/'.str_repeat('a', 2047), [], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $this->postJson('/'.str_repeat('a', 2048), [], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(414);
    expect(DB::table('idempotency_records')->count())->toBe(1);
});

it('treats UUID keys in different letter cases as distinct key strings', function (): void {
    $runs = 0;
    Route::post('/api/pre-release', function () use (&$runs) {
        return response()->json(['run' => ++$runs], 201);
    })->middleware(HandleIdempotencyMiddleware::class);
    $key = '550e8400-e29b-41d4-a716-446655440099';

    $this->postJson('/api/pre-release', [], ['Idempotency-Key' => $key])->assertCreated()->assertJsonPath('run', 1);
    $this->postJson('/api/pre-release', [], ['Idempotency-Key' => strtoupper($key)])->assertCreated()->assertJsonPath('run', 2);
});

it('reserves generated bucket prefixes even for short product buckets', function (string $prefix): void {
    configurePreReleaseDatabase();
    $rawBucket = $prefix.str_repeat('a', 64);
    $this->app->instance(CredentialBucketResolverContract::class, new FakeCredentialBucketResolver($rawBucket));
    Route::post('/api/pre-release', static fn () => response()->json([], 201))->middleware(HandleIdempotencyMiddleware::class);

    $this->postJson('/api/pre-release', [], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    expect(DB::table('idempotency_records')->sole()->bucket)->toBe('v1:sha256:'.hash('sha256', $rawBucket));
})->with(['v1:organisation:sha256:', 'v1:sha256:', 'v1:anonymous:hmac-sha256:']);

it('rejects invalid trusted organisation identifiers before creating claims', function (mixed $organisationId): void {
    $request = Request::create('/api/pre-release', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid(),
    ]);
    $request->attributes->set(HandleIdempotencyMiddleware::ORGANISATION_ID_ATTRIBUTE, $organisationId);

    expect(fn () => app(HandleIdempotencyMiddleware::class)->handle($request, static fn () => response('wrong')))
        ->toThrow(InvalidArgumentException::class, 'The organisation id must be a UUID.');
})->with(['friendly-slug', 42]);
