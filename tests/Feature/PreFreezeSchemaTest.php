<?php

declare(strict_types=1);

/*
 * The create migration is editable until 1.0 and frozen afterwards. These
 * assertions keep the contract choices in the migration rather than in a later
 * alter migration: date types, identifier widths and the lookups the eraser and
 * prune command need. Engine-specific collation assertions run on the MySQL and
 * MariaDB targets of the package matrix; SQLite cannot prove NO PAD behaviour.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::dropIfExists('idempotency_records');
    /** @var Migration $migration */
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_22_000001_create_idempotency_records_table.php';
    $migration->up();
});

/**
 * @return array<string, mixed>
 */
function idempotencyColumn(string $name): array
{
    foreach (Schema::getColumns('idempotency_records') as $column) {
        if (($column['name'] ?? null) === $name) {
            return $column;
        }
    }

    throw new RuntimeException("Missing idempotency_records.{$name}.");
}

/**
 * @return list<string>
 */
function idempotencyIndexColumns(string $name): array
{
    foreach (Schema::getIndexes('idempotency_records') as $index) {
        if (($index['name'] ?? null) === $name) {
            /** @var list<string> $columns */
            $columns = array_values((array) ($index['columns'] ?? []));

            return $columns;
        }
    }

    throw new RuntimeException("Missing idempotency_records index {$name}.");
}

/**
 * Laravel's column metadata drops the declared length, so read the SQL type
 * from the engine to pin string widths across SQLite, MySQL and PostgreSQL.
 */
function idempotencySqlType(string $name): string
{
    $driver = DB::connection()->getDriverName();

    $declaredType = match ($driver) {
        // SQLite drops string lengths from column metadata, but keeps the
        // original CREATE TABLE statement in sqlite_master.
        'sqlite' => (function () use ($name): string {
            $statement = (string) data_get(DB::selectOne(
                "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
                ['idempotency_records'],
            ), 'sql', '');
            $pattern = '/["`\[]?'.preg_quote($name, '/').'["`\]]?\s+([^,]+)/i';

            return preg_match($pattern, $statement, $match) === 1 ? (string) $match[1] : '';
        })(),
        'mysql', 'mariadb' => data_get(DB::selectOne(
            'SELECT COLUMN_TYPE AS column_type FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            ['idempotency_records', $name],
        ), 'column_type', ''),
        'pgsql' => data_get(DB::selectOne(
            'SELECT format_type(a.atttypid, a.atttypmod) AS column_type
             FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid
             WHERE c.relname = ? AND a.attname = ? AND a.attnum > 0',
            ['idempotency_records', $name],
        ), 'column_type', ''),
        default => '',
    };

    return strtolower((string) $declaredType);
}

it('never uses a MySQL TIMESTAMP column', function (): void {
    $isPostgres = DB::connection()->getDriverName() === 'pgsql';
    $mysqlTimestampColumns = [];

    foreach (Schema::getColumns('idempotency_records') as $column) {
        $type = strtolower((string) ($column['type'] ?? '').' '.(string) ($column['type_name'] ?? ''));

        if (! str_contains($type, 'timestamp')) {
            continue;
        }

        // Laravel's dateTime maps to PostgreSQL's timestamp without time zone,
        // which has no 2038 limit; MySQL's TIMESTAMP is the type this forbids.
        if ($isPostgres && str_contains($type, 'timestamp without')) {
            continue;
        }

        $mysqlTimestampColumns[] = (string) ($column['name'] ?? 'unknown');
    }

    expect($mysqlTimestampColumns)->toBe([], 'Every date column must be dateTime, not MySQL TIMESTAMP.');
});

it('keeps the request id wide enough for every X-Request-Id in the fleet', function (): void {
    $migrationSource = (string) file_get_contents(dirname(__DIR__, 2).'/database/migrations/2026_11_22_000001_create_idempotency_records_table.php');

    expect($migrationSource)->toMatch("/->string\('request_id', 128\)/")
        ->and(idempotencyColumn('request_id')['nullable'] ?? null)->toBeTrue();

    if (DB::connection()->getDriverName() !== 'sqlite') {
        expect(idempotencySqlType('request_id'))->toContain('128');
    }
});

it('keeps the row format version named schema_version', function (): void {
    $definition = idempotencyColumn('schema_version');

    expect(Schema::hasColumn('idempotency_records', 'format_version'))->toBeFalse()
        ->and(str_contains((string) ($definition['default'] ?? ''), '1'))->toBeTrue();
});

it('writes created_at from PHP instead of a database default', function (): void {
    foreach (['created_at', 'updated_at', 'completed_at'] as $columnName) {
        $definition = idempotencyColumn($columnName);

        expect($definition['default'] ?? null)->toBeNull("{$columnName} must have no database default.");
    }
});

it('indexes the organisation lookup used by erasure and export', function (): void {
    $expectedName = 'idempotency_records_organisation_id_index';

    expect(idempotencyIndexColumns($expectedName))->toBe(['organisation_id']);
});

it('uses NO PAD binary collations for case-exact identifiers on MySQL and MariaDB', function (): void {
    $connection = DB::connection();

    if (! $connection instanceof MySqlConnection) {
        $this->markTestSkipped('NO PAD collations can only be inspected on MySQL and MariaDB.');
    }

    $expectedCollation = $connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin';

    foreach (['bucket', 'user_id'] as $columnName) {
        expect(idempotencyColumn($columnName)['collation'] ?? null)->toBe($expectedCollation);
    }
});

it('does not add an alter migration to the package', function (): void {
    $migrations = glob(dirname(__DIR__, 2).'/database/migrations/*.php') ?: [];

    expect(array_values(array_filter(
        $migrations,
        static fn (string $path): bool => ! str_contains(basename($path), 'create_'),
    )))->toBe([]);
});
