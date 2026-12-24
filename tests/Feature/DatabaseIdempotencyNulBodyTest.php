<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\HttpBasics\Idempotency\ClaimOutcomeEnum;
use Qiick\HttpBasics\Idempotency\DatabaseIdempotencyStore;
use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;
use Qiick\HttpBasics\Idempotency\ReplayableResponseData;

beforeEach(function (): void {
    Schema::dropIfExists('idempotency_records');
    /** @var Migration $migration */
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_22_000001_create_idempotency_records_table.php';
    $migration->up();
});

afterEach(function (): void {
    DB::purge();
});

// pdo_pgsql cuts a text parameter at its first NUL byte, and a valid UTF-8 body may contain one.
it('replays every byte of a body that contains a NUL byte', function (): void {
    $store = new DatabaseIdempotencyStore(DB::connection(), new Repository(new ArrayStore), 'idempotency_records', 86400, 60, 60);
    $scope = new IdempotencyScopeData('tenant:1', 'POST', '/api/export');
    $fingerprint = 'v2:sha256:'.hash('sha256', 'request');
    $body = "col1\0col2\n";

    $claim = $store->claim($scope, 'key-1', $fingerprint, new DateTimeImmutable, idempotencyContext());
    $store->complete($claim, new ReplayableResponseData(201, ['content-type' => 'text/plain'], $body), new DateTimeImmutable);

    $retry = $store->claim($scope, 'key-1', $fingerprint, new DateTimeImmutable, idempotencyContext());

    expect($retry->outcome)->toBe(ClaimOutcomeEnum::Replay)
        ->and($retry->replay?->body)->toBe($body)
        ->and(DB::table('idempotency_records')->value('body_encoding'))->toBe('base64');
});

it('keeps a body without a NUL byte readable in the table', function (): void {
    $store = new DatabaseIdempotencyStore(DB::connection(), new Repository(new ArrayStore), 'idempotency_records', 86400, 60, 60);
    $scope = new IdempotencyScopeData('tenant:1', 'POST', '/api/export');

    $claim = $store->claim($scope, 'key-1', 'v2:sha256:'.hash('sha256', 'request'), new DateTimeImmutable, idempotencyContext());
    $store->complete($claim, new ReplayableResponseData(201, [], 'è'), new DateTimeImmutable);

    $row = DB::table('idempotency_records')->sole();

    expect($row->body)->toBe('è')->and($row->body_encoding)->toBe('utf-8');
});
