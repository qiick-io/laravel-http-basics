<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Services;

use Illuminate\Database\Schema\Builder;
use Qiick\HttpBasics\Idempotency\IdempotencyRecord;

/**
 * Compares the live deployment schema with the package's storage contract.
 *
 * @internal
 */
final class IdempotencySchemaService
{
    /** @return list<string> Schema mismatches on the configured idempotency connection. */
    public function problems(Builder $schema): array
    {
        /** @var array{tables: array<string, array{columns: array<string, array{string, ?bool}>, indexes: array<string, list<string>>, case_exact: list<string>, generated: list<string>, removed: list<string>}>, types: array<string, array<string, string>>, collations: array<string, list<string|null>>} $contract */
        $contract = require __DIR__.'/../../database/schema/http-basics.php';
        $table = IdempotencyRecord::TABLE_NAME;
        $expected = $contract['tables'][$table];
        $driver = $schema->getConnection()->getDriverName();
        $types = $contract['types'][$driver] ?? $contract['types']['mysql'];
        $collations = $contract['collations'][$driver] ?? [];

        // Laravel's schema metadata methods read from the writer.
        $columns = array_column($schema->getColumns($table), null, 'name');

        if ($columns === []) {
            return ["Table [{$table}] is missing or not visible."];
        }

        // Retain the data-plane read check: seeing metadata does not grant SELECT.
        $schema->getConnection()->table($table)->useWritePdo()->exists();

        return [
            ...$this->columnProblems($table, $columns, $expected['columns'], $types, $expected['case_exact'], $collations),
            ...$this->indexProblems($schema, $table, $expected['indexes']),
            ...$this->generatedColumnProblems($table, $columns, $expected['generated'], $expected['removed']),
        ];
    }

    /**
     * @param  array<string, array{type: string, nullable: bool, collation: ?string}>  $columns
     * @param  array<string, array{string, ?bool}>  $expectedColumns
     * @param  array<string, string>  $types
     * @param  list<string>  $caseExactColumns
     * @param  list<string|null>  $collations
     * @return list<string>
     */
    private function columnProblems(string $table, array $columns, array $expectedColumns, array $types, array $caseExactColumns, array $collations): array
    {
        $problems = [];

        foreach ($expectedColumns as $column => [$type, $isNullable]) {
            $name = "{$table}.{$column}";
            $actual = $columns[$column] ?? null;

            if ($actual === null) {
                $problems[] = "Column [{$name}] is missing.";

                continue;
            }

            if (preg_match('~\A(?:'.$types[$type].')\z~', $actual['type']) !== 1) {
                $problems[] = "Column [{$name}] must use {$type}; found {$actual['type']}.";
            }

            if ($isNullable !== null && $actual['nullable'] !== $isNullable) {
                $nullability = $isNullable ? 'allow NULL' : 'be NOT NULL';
                $problems[] = "Column [{$name}] must {$nullability}.";
            }

            if (in_array($column, $caseExactColumns, true) && ! in_array($actual['collation'], $collations, true)) {
                $problems[] = "Column [{$name}] must use a case-exact collation.";
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, array{generation?: array{type: ?string}|null}>  $columns
     * @param  list<string>  $generatedColumns
     * @param  list<string>  $removedColumns
     * @return list<string>
     */
    private function generatedColumnProblems(string $table, array $columns, array $generatedColumns, array $removedColumns): array
    {
        $problems = [];

        foreach ($generatedColumns as $column) {
            if (isset($columns[$column]) && ($columns[$column]['generation']['type'] ?? null) !== 'stored') {
                $problems[] = "Column [{$table}.{$column}] must be generated and stored.";
            }
        }

        foreach ($removedColumns as $column) {
            if (isset($columns[$column])) {
                $problems[] = "Column [{$table}.{$column}] belongs to an obsolete schema.";
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, list<string>>  $expectedIndexes
     * @return list<string>
     */
    private function indexProblems(Builder $schema, string $table, array $expectedIndexes): array
    {
        $actualIndexes = [];

        foreach ($schema->getIndexes($table) as $index) {
            $kind = $index['primary'] ? 'primary' : ($index['unique'] ? 'unique' : 'index');
            $actualIndexes[$kind][] = implode(', ', $index['columns']);
        }

        $problems = [];

        foreach ($expectedIndexes as $kind => $indexColumns) {
            foreach (array_diff($indexColumns, $actualIndexes[$kind] ?? []) as $missingColumns) {
                $problems[] = "Missing {$kind} on [{$table} ({$missingColumns})].";
            }
        }

        return $problems;
    }
}
