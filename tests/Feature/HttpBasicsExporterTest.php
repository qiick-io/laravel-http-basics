<?php

declare(strict_types=1);

/*
 * F37 export contract: the exporter mirrors the eraser's store inventory and
 * subject filter, reads only, and returns JSON-encodable values without secrets.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\HttpBasics\Erasure\HttpBasicsEraser;
use Qiick\HttpBasics\Erasure\OrganisationScopeUnsupportedException;
use Qiick\HttpBasics\Export\HttpBasicsExporter;

beforeEach(function (): void {
    Schema::dropIfExists('idempotency_records');
    /** @var Migration $migration */
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_22_000001_create_idempotency_records_table.php';
    $migration->up();

    config([
        'http-basics.idempotency.store' => 'database',
        'http-basics.idempotency.cache_store' => 'array',
    ]);
});

afterEach(function (): void {
    Schema::dropIfExists('idempotency_records');
});

/**
 * @param  array<string, mixed>  $overrides
 */
function seedExportRow(array $overrides = []): array
{
    $row = array_merge([
        'public_id' => (string) Str::uuid7(),
        'bucket' => 'session:user-1',
        'user_id' => 'user-1',
        'organisation_id' => null,
        'credential_public_id' => null,
        'key_hash' => hash('sha256', (string) Str::uuid()),
        'key_format' => 'uuid',
        'method' => 'POST',
        'path' => '/items',
        'fingerprint' => hash('sha256', 'request'),
        'fingerprint_version' => 2,
        'lease' => str_repeat('a', 64),
        'status' => 'completed',
        'status_code' => 201,
        'headers_json' => '{"Location":"/items/1"}',
        'body' => '{"id":1}',
        'body_encoding' => 'utf-8',
        'request_id' => str_repeat('r', 128),
        'trace_id' => str_repeat('a', 32),
        'metadata' => '{"subject.email":"person@example.test"}',
        'schema_version' => 1,
        'completed_at' => '2026-11-30 10:00:00',
        'created_at' => '2026-11-30 09:00:00',
        'updated_at' => '2026-11-30 09:30:00',
        'expires_at' => '2026-12-01 10:00:00',
    ], $overrides);

    DB::table('idempotency_records')->insert($row);

    return $row;
}

it('resolves from the container without arguments and covers the eraser stores', function (): void {
    $exporter = app(HttpBasicsExporter::class);
    $report = app(HttpBasicsEraser::class)->erase(
        'user-1',
        (string) Str::uuid(),
        HttpBasicsEraser::DELETE,
        dryRun: true,
    );

    expect($exporter)->toBeInstanceOf(HttpBasicsExporter::class)
        ->and(array_keys($exporter->export('user-1', (string) Str::uuid())))->toBe(array_keys($report->stores));
});

it('exports only the subject rows, using the fixed table name', function (): void {
    $userPublicId = (string) Str::uuid();
    $credentialPublicId = (string) Str::uuid();
    $organisationId = (string) Str::uuid();

    seedExportRow(['user_id' => 'subject', 'path' => '/by-user', 'organisation_id' => $organisationId]);
    seedExportRow(['user_id' => 'subject', 'credential_public_id' => $credentialPublicId, 'path' => '/by-key']);
    seedExportRow(['user_id' => 'other', 'credential_public_id' => (string) Str::uuid(), 'path' => '/other']);
    config(['http-basics.idempotency.database.table' => 'idempotency_custom']);

    $export = app(HttpBasicsExporter::class)->export(
        'subject',
        $userPublicId,
        [strtoupper($credentialPublicId)],
    );

    expect(array_keys($export))->toBe(['idempotency_records', 'cache:array'])
        ->and($export['idempotency_records']['basis'])->toBe('observed')
        ->and(array_column($export['idempotency_records']['rows'], 'path'))->toBe(['/by-user', '/by-key'])
        ->and($export['cache:array'])->toBe(['basis' => 'observed', 'rows' => []]);
});

it('exports a freshly written subject row when the read replica is behind', function (): void {
    $row = seedExportRow();
    $replica = new PDO('sqlite::memory:');
    $replica->exec('CREATE TABLE idempotency_records (id INTEGER PRIMARY KEY, user_id TEXT, credential_public_id TEXT)');

    $connection = clone DB::connection();
    $connection->setReadPdo($replica);
    $connection->setRecordModificationState(false);

    expect($connection->table('idempotency_records')->count())->toBe(0);

    $export = (new HttpBasicsExporter($connection, 'array'))->export('user-1', (string) Str::uuid());

    expect(array_column($export['idempotency_records']['rows'], 'public_id'))->toBe([$row['public_id']]);
});

it('exports a credential-only match as a reference without the other subject values', function (): void {
    $subjectPublicId = (string) Str::uuid();
    $seeded = seedExportRow([
        'user_id' => 'other-user',
        'credential_public_id' => $subjectPublicId,
        'bucket' => 'session:other-user',
        'organisation_id' => (string) Str::uuid(),
        'path' => '/other/private',
        'metadata' => '{"other.secret":"value"}',
        'request_id' => str_repeat('x', 128),
        'trace_id' => str_repeat('b', 32),
        'created_at' => '2026-11-30 11:00:00',
    ]);

    $export = app(HttpBasicsExporter::class)->export('subject', strtoupper($subjectPublicId));

    expect($export['idempotency_records']['rows'])->toBe([[
        'type' => 'idempotency_record_reference',
        'public_id' => $seeded['public_id'],
        'method' => 'POST',
        'status' => 'completed',
        'completed_at' => '2026-11-30T10:00:00Z',
        'created_at' => '2026-11-30T11:00:00Z',
    ]])
        ->and(json_encode($export, flags: JSON_THROW_ON_ERROR))->toBeString();
});

it('exports persisted fractional seconds at the same UTC precision as whole seconds', function (): void {
    $subjectPublicId = (string) Str::uuid();
    seedExportRow([
        'completed_at' => '2026-11-30 10:00:00.123456',
        'expires_at' => '2026-12-01 10:00:00.000001',
    ]);
    seedExportRow([
        'user_id' => 'another-user',
        'credential_public_id' => $subjectPublicId,
        'created_at' => '2026-11-30 09:00:00.1',
    ]);

    $rows = app(HttpBasicsExporter::class)->export('user-1', $subjectPublicId)['idempotency_records']['rows'];

    expect($rows[0]['completed_at'])->toBe('2026-11-30T10:00:00Z')
        ->and($rows[0]['expires_at'])->toBe('2026-12-01T10:00:00Z')
        ->and($rows[1]['created_at'])->toBe('2026-11-30T09:00:00Z');
});

it('exports a credential match without a user id as the subject own row', function (): void {
    $credentialPublicId = (string) Str::uuid();
    seedExportRow(['user_id' => null, 'credential_public_id' => $credentialPublicId, 'path' => '/by-key-only']);

    $rows = app(HttpBasicsExporter::class)->export('subject', (string) Str::uuid(), [$credentialPublicId])['idempotency_records']['rows'];

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->not->toHaveKey('type')
        ->and($rows[0]['path'])->toBe('/by-key-only')
        ->and($rows[0]['credential_public_id'])->toBe($credentialPublicId);
});

it('narrows an export to one organisation', function (): void {
    $userPublicId = (string) Str::uuid();
    $organisationId = (string) Str::uuid();

    seedExportRow(['user_id' => 'subject', 'path' => '/in-scope', 'organisation_id' => $organisationId]);
    seedExportRow(['user_id' => 'subject', 'path' => '/out-of-scope', 'organisation_id' => (string) Str::uuid()]);
    seedExportRow(['user_id' => 'subject', 'path' => '/unscoped']);

    $export = app(HttpBasicsExporter::class)->export('subject', $userPublicId, [], strtoupper($organisationId));

    expect(array_column($export['idempotency_records']['rows'], 'path'))->toBe(['/in-scope']);
});

it('returns plain JSON values without lookup hashes, leases or replay content', function (): void {
    seedExportRow(['metadata' => '{"upload": {"name": "reçus/receipt.pdf", "pages": [1, 2], "attributes": {}}}']);
    seedExportRow(['metadata' => null, 'completed_at' => null]);
    $before = DB::table('idempotency_records')->get()->all();

    $previousTimezone = date_default_timezone_get();
    date_default_timezone_set('Europe/Rome');

    try {
        $export = app(HttpBasicsExporter::class)->export('user-1', (string) Str::uuid());
    } finally {
        date_default_timezone_set($previousTimezone);
    }

    $wire = json_decode(json_encode($export, flags: JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
    $row = $export['idempotency_records']['rows'][0];
    [$owned, $pending] = $wire->idempotency_records->rows;

    expect($owned)->toBeInstanceOf(stdClass::class)
        ->and(array_keys($row))->toBe([
            'public_id', 'bucket', 'user_id', 'organisation_id', 'credential_public_id',
            'key_format', 'method', 'path', 'fingerprint_version',
            'status', 'status_code', 'body_encoding', 'request_id', 'trace_id',
            'schema_version', 'completed_at', 'created_at', 'updated_at', 'expires_at', 'metadata',
        ])
        ->and($row['request_id'])->toBe(str_repeat('r', 128))
        ->and($owned->created_at)->toBe('2026-11-30T09:00:00Z')
        ->and($owned->updated_at)->toBe('2026-11-30T09:30:00Z')
        ->and($owned->completed_at)->toBe('2026-11-30T10:00:00Z')
        ->and($owned->expires_at)->toBe('2026-12-01T10:00:00Z')
        // Every cell is a scalar or null (the fleet export contract): metadata is one compact JSON string.
        ->and(array_filter($row, static fn (mixed $cell): bool => $cell !== null && ! is_scalar($cell)))->toBe([])
        ->and($owned->metadata)->toBe('{"upload":{"name":"reçus/receipt.pdf","pages":[1,2],"attributes":{}}}')
        ->and($pending->completed_at)->toBeNull()
        ->and($pending->metadata)->toBeNull()
        ->and(DB::table('idempotency_records')->get()->all())->toEqual($before);
});

// A subject with 100,000 records of 2 KB needed 730 MB, because the export read the bodies it never returns.
it('does not read replay bodies or headers, and fills every exported column', function (): void {
    seedExportRow([
        'organisation_id' => (string) Str::uuid(),
        'credential_public_id' => (string) Str::uuid(),
    ]);
    DB::enableQueryLog();

    $rows = app(HttpBasicsExporter::class)->export('user-1', (string) Str::uuid())['idempotency_records']['rows'];

    expect($rows[0])->not->toContain(null)
        ->and(DB::getQueryLog()[0]['query'])->not->toMatch('/\*|\b(?:body|headers_json|key_hash|fingerprint|lease)\b/');
});

it('exports a subject with more records than one page, in id order', function (): void {
    $seeded = seedExportRow();
    $paths = array_map(static fn (int $number): string => '/items/'.$number, range(1, 500));

    foreach (array_chunk($paths, 100) as $chunk) {
        DB::table('idempotency_records')->insert(array_map(static fn (string $path): array => [
            ...$seeded,
            'public_id' => (string) Str::uuid7(),
            'key_hash' => hash('sha256', $path),
            'path' => $path,
        ], $chunk));
    }

    seedExportRow(['user_id' => 'other', 'path' => '/other']);
    DB::enableQueryLog();

    $rows = app(HttpBasicsExporter::class)->export('user-1', (string) Str::uuid())['idempotency_records']['rows'];

    expect(array_column($rows, 'path'))->toBe(['/items', ...$paths])
        ->and(array_column(DB::getQueryLog(), 'query'))->toHaveCount(2)->each->toContain('limit 500');
});

it('refuses malformed subject and organisation identifiers', function (string $argument, mixed $value): void {
    $exporter = app(HttpBasicsExporter::class);
    $userPublicId = (string) Str::uuid();

    expect(fn () => match ($argument) {
        'user_public_id' => $exporter->export('user-1', $value),
        'public_ids' => $exporter->export('user-1', $userPublicId, [$value]),
        'organisation_id' => $exporter->export('user-1', $userPublicId, [], $value),
    })->toThrow(InvalidArgumentException::class);
})->with([
    'user public id' => ['user_public_id', 'not-a-uuid'],
    'public id' => ['public_ids', 42],
    'organisation id' => ['organisation_id', 'not-a-uuid'],
]);

it('returns an empty cache-only export and refuses an organisation filter', function (): void {
    config(['http-basics.idempotency.store' => 'cache']);
    $exporter = app(HttpBasicsExporter::class);
    $userPublicId = (string) Str::uuid();

    expect($exporter->export('user-1', $userPublicId))->toBe([
        'idempotency_records' => ['basis' => 'observed', 'rows' => []],
        'cache:array' => ['basis' => 'observed', 'rows' => []],
    ]);

    expect(fn () => $exporter->export('user-1', $userPublicId, [], (string) Str::uuid()))
        ->toThrow(OrganisationScopeUnsupportedException::class);
});

it('keeps the subject identifiers out of a database error', function (): void {
    Schema::dropIfExists('idempotency_records');
    $userPublicId = (string) Str::uuid();
    $credentialPublicId = (string) Str::uuid();

    try {
        app(HttpBasicsExporter::class)->export('user-4711', $userPublicId, [$credentialPublicId]);
        $this->fail('The export did not fail.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())
            ->toStartWith('Failed to export database idempotency records (Illuminate\Database\QueryException, code ')
            ->not->toContain('user-4711')
            ->not->toContain($userPublicId)
            ->not->toContain($credentialPublicId)
            ->and($exception->getPrevious())->toBeNull();
    }
});

it('keeps subject identifiers out of stack traces of export and erase', function (string $class, string $method, array $parameters): void {
    $sensitive = array_values(array_map(
        static fn (ReflectionParameter $parameter): string => $parameter->getName(),
        array_filter(
            (new ReflectionMethod($class, $method))->getParameters(),
            static fn (ReflectionParameter $parameter): bool => $parameter->getAttributes(SensitiveParameter::class) !== [],
        ),
    ));

    expect($sensitive)->toBe($parameters);
})->with([
    'export' => [HttpBasicsExporter::class, 'export', ['userId', 'userPublicId', 'publicIds']],
    'erase' => [HttpBasicsEraser::class, 'erase', ['userId', 'userPublicId', 'publicIds', 'identifiers']],
]);
