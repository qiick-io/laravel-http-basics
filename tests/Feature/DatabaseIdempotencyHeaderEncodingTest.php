<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\HttpBasics\Contracts\CredentialBucketResolverContract;
use Qiick\HttpBasics\Contracts\IdempotencyStoreContract;
use Qiick\HttpBasics\Idempotency\ClaimOutcomeEnum;
use Qiick\HttpBasics\Idempotency\HandleIdempotencyMiddleware;
use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;
use Qiick\HttpBasics\Idempotency\IdempotencyStoreException;
use Qiick\HttpBasics\Idempotency\ReplayableResponseData;
use Qiick\HttpBasics\Testing\FakeCredentialBucketResolver;

beforeEach(function (): void {
    config([
        'http-basics.idempotency.store' => 'database',
        'http-basics.idempotency.cache_store' => 'array',
    ]);
    Schema::dropIfExists('idempotency_records');
    /** @var Migration $migration */
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_22_000001_create_idempotency_records_table.php';
    $migration->up();

    $this->app->instance(CredentialBucketResolverContract::class, new FakeCredentialBucketResolver('account:42'));
});

afterEach(function (): void {
    Schema::dropIfExists('idempotency_records');
});

// JSON cannot hold the raw bytes. The write used to fail after the handler ran, and a retry past the stale window ran it again.
it('replays a header that is not valid UTF-8 byte for byte, also past the stale window', function (): void {
    $runs = 0;
    Route::post('/api/files', function () use (&$runs) {
        $runs++;

        return response()->json(['id' => 1], 201)->header('Location', "/files/caf\xE9");
    })->middleware(HandleIdempotencyMiddleware::class);
    $headers = ['Idempotency-Key' => (string) Str::uuid()];

    $this->postJson('/api/files', [], $headers)->assertCreated();
    $this->travel(2)->minutes();
    $replay = $this->postJson('/api/files', [], $headers)
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertHeader('Content-Type', 'application/json');

    expect($replay->headers->get('Location'))->toBe("/files/caf\xE9")
        ->and($runs)->toBe(1)
        // Earlier releases read only version 1, so they refuse this row instead of replaying base64.
        ->and((int) DB::table('idempotency_records')->value('schema_version'))->toBe(2);
});

// Base64 covers header values only. Any other response JSON cannot hold must still never free the key.
it('seals the key when the response headers cannot be encoded', function (): void {
    $store = app(IdempotencyStoreContract::class);
    $scope = new IdempotencyScopeData('tenant:1', 'POST', '/api/files');
    $fingerprint = 'v2:sha256:'.hash('sha256', 'request');
    $claim = $store->claim($scope, 'key-1', $fingerprint, new DateTimeImmutable, idempotencyContext());

    expect(fn () => $store->complete($claim, new ReplayableResponseData(201, ["x-caf\xE9" => 'value'], '{}'), new DateTimeImmutable))
        ->toThrow(IdempotencyStoreException::class, 'Failed to persist idempotent response; sealed unreplayable.')
        ->and($store->claim($scope, 'key-1', $fingerprint, new DateTimeImmutable('+2 minutes'), idempotencyContext())->outcome)
        ->toBe(ClaimOutcomeEnum::NotReplayable);
});

it('keeps valid UTF-8 headers readable in the table', function (): void {
    Route::post('/api/files', fn () => response()->json([], 201)->header('Location', '/files/è'))
        ->middleware(HandleIdempotencyMiddleware::class);

    $this->postJson('/api/files', [], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $row = DB::table('idempotency_records')->sole();

    expect((int) $row->schema_version)->toBe(1)
        ->and(json_decode($row->headers_json, true)['location'])->toBe('/files/è');
});
