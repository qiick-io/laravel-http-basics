<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\MassAssignmentException;
use Qiick\HttpBasics\Idempotency\IdempotencyRecord;

it('always uses the migration table, whatever a published config says', function (mixed $configured): void {
    config(['http-basics.idempotency.database.table' => $configured]);

    expect((new IdempotencyRecord)->getTable())->toBe('idempotency_records');
})->with([
    'custom' => ['idempotency_custom'],
    'empty' => [''],
    'not a string' => [['idempotency_custom']],
]);

it('uses the configured connection, or the default when it is blank', function (mixed $configured, ?string $expected): void {
    config(['http-basics.idempotency.database.connection' => $configured]);

    expect((new IdempotencyRecord)->getConnectionName())->toBe($expected);
})->with([
    'custom' => ['idempotency', 'idempotency'],
    'empty' => ['', null],
]);

it('refuses a database connection that is not a string', function (): void {
    config(['http-basics.idempotency.database.connection' => ['idempotency']]);

    expect(fn () => (new IdempotencyRecord)->getConnectionName())
        ->toThrow(InvalidArgumentException::class, 'http-basics.idempotency.database.connection must be a string or null.');
});

it('guards audit and replay columns against mass assignment', function (): void {
    $record = new IdempotencyRecord;

    expect(fn () => $record->fill(['status' => 'completed']))
        ->toThrow(MassAssignmentException::class)
        ->and($record->getAttributes())->toBe([]);
});
