<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Export;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDOException;
use Qiick\HttpBasics\Erasure\OrganisationScopeUnsupportedException;
use Qiick\HttpBasics\Idempotency\IdempotencyRecord;
use RuntimeException;
use stdClass;

/**
 * @api GDPR Art. 15 / 20 export of one person's data held by this package.
 *
 * The store list and the subject filter mirror HttpBasicsEraser: every row the
 * eraser can reach is exported here. Only rows the subject owns (their user id, or
 * no user id and their credential) carry their full values; a credential match on
 * another user's row becomes a reference, because that row belongs to someone else. Irreversible hashes, leases, replay headers
 * and response bodies are left out entirely.
 */
final class HttpBasicsExporter
{
    private const int CHUNK_SIZE = 500;

    public function __construct(
        private readonly ?Connection $connection,
        private readonly string $cacheName,
    ) {}

    /**
     * @param  array<array-key, mixed>  $publicIds  principal and credential UUIDs from the product snapshot
     * @return array<string, array{basis: 'provided'|'observed', rows: list<array<string, scalar|null>>}>
     *
     * @throws InvalidArgumentException for malformed subject arguments
     * @throws OrganisationScopeUnsupportedException when the cache-only store cannot filter by organisation
     * @throws RuntimeException when the database fails; the message names only the exception class and code
     */
    public function export(
        #[\SensitiveParameter]
        string $userId,
        #[\SensitiveParameter]
        string $userPublicId,
        #[\SensitiveParameter]
        array $publicIds = [],
        ?string $organisationId = null,
    ): array {
        $credentialPublicIds = $this->validatedPublicIds($userPublicId, $publicIds);
        $organisationId = $this->normalizeOrganisationId($organisationId);

        if ($this->connection === null) {
            if ($organisationId !== null) {
                throw new OrganisationScopeUnsupportedException('Organisation-scoped export requires database-backed idempotency.');
            }

            return $this->stores([]);
        }

        $query = $this->connection->table(IdempotencyRecord::TABLE_NAME)
            // A lagging read replica can omit newly written subject records.
            ->useWritePdo()
            // Only what a row can show: reading replay bodies and headers just to drop them could exhaust the memory.
            ->select([
                'id', 'public_id', 'bucket', 'user_id', 'organisation_id', 'credential_public_id',
                'key_format', 'method', 'path', 'fingerprint_version', 'status', 'status_code',
                'body_encoding', 'request_id', 'trace_id', 'schema_version',
                'completed_at', 'created_at', 'updated_at', 'expires_at', 'metadata',
            ])
            ->where(static fn (Builder $builder): Builder => $builder->where('user_id', $userId)->orWhereIn('credential_public_id', $credentialPublicIds));

        if ($organisationId !== null) {
            $query->where('organisation_id', $organisationId);
        }

        $rows = [];

        try {
            // Pages follow the id, so the order is reproducible on every engine.
            foreach ($query->lazyById(self::CHUNK_SIZE) as $row) {
                $values = $this->rowValues($row);
                $rows[] = $this->isOwnedBySubject($values, $userId)
                    ? $this->exportRow($values)
                    : $this->referenceRow($values);
            }
        } catch (PDOException $exception) {
            // Query exceptions embed the bindings (user id, public UUIDs). Keep only the class and code, never chain.
            throw new RuntimeException(sprintf(
                'Failed to export database idempotency records (%s, code %s).',
                $exception::class,
                (string) $exception->getCode(),
            ));
        }

        return $this->stores($rows);
    }

    /**
     * The query builder returns stdClass rows; narrow their dynamic properties to
     * the string-keyed map the export contract promises.
     *
     * @return array<string, mixed>
     */
    private function rowValues(object $row): array
    {
        $values = [];

        foreach (get_object_vars($row) as $columnName => $value) {
            if (is_string($columnName)) {
                $values[$columnName] = $value;
            }
        }

        return $values;
    }

    /**
     * A subject owns a claim when the record's user id is theirs, or when it has no
     * user id and was matched through the subject's credential (API-key traffic
     * without a signed-in user): the eraser treats both as the subject's. Only a
     * credential match on a row with another user id is someone else's claim.
     *
     * @param  array<string, mixed>  $row
     */
    private function isOwnedBySubject(array $row, string $userId): bool
    {
        $rowUserId = $this->scalar($row, 'user_id');

        return $rowUserId === null || $rowUserId === $userId;
    }

    /**
     * The reference carries only what belongs to the person who acted: the
     * operation's public id, what they did and when. The owner's bucket, path,
     * scope, metadata, request ids and replay data are deliberately absent
     * because they can identify or describe the other subject.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, scalar|null>
     */
    private function referenceRow(array $row): array
    {
        return [
            'type' => 'idempotency_record_reference',
            'public_id' => $this->scalar($row, 'public_id'),
            'method' => $this->scalar($row, 'method'),
            'status' => $this->scalar($row, 'status'),
            'completed_at' => $this->utcTimestamp($row, 'completed_at'),
            'created_at' => $this->utcTimestamp($row, 'created_at'),
        ];
    }

    private function normalizeOrganisationId(?string $organisationId): ?string
    {
        if ($organisationId === null) {
            return null;
        }

        if (! Str::isUuid($organisationId)) {
            throw new InvalidArgumentException('The organisation id must be a UUID.');
        }

        return strtolower($organisationId);
    }

    /**
     * The same trust boundary as the eraser's: every supplied public id must be
     * a UUID, and the subject's own public id is always one of them.
     *
     * @param  array<array-key, mixed>  $publicIds
     * @return list<string>
     */
    private function validatedPublicIds(string $userPublicId, array $publicIds): array
    {
        $credentialPublicIds = [];

        foreach ([$userPublicId, ...$publicIds] as $publicId) {
            if (! is_string($publicId) || ! Str::isUuid($publicId)) {
                throw new InvalidArgumentException('Export public identifiers must be UUIDs.');
            }

            $credentialPublicIds[] = strtolower($publicId);
        }

        return $credentialPublicIds;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, scalar|null>
     */
    private function exportRow(array $row): array
    {
        return [
            'public_id' => $this->scalar($row, 'public_id'),
            'bucket' => $this->scalar($row, 'bucket'),
            'user_id' => $this->scalar($row, 'user_id'),
            'organisation_id' => $this->scalar($row, 'organisation_id'),
            'credential_public_id' => $this->scalar($row, 'credential_public_id'),
            'key_format' => $this->scalar($row, 'key_format'),
            'method' => $this->scalar($row, 'method'),
            'path' => $this->scalar($row, 'path'),
            'fingerprint_version' => $this->scalar($row, 'fingerprint_version'),
            'status' => $this->scalar($row, 'status'),
            'status_code' => $this->scalar($row, 'status_code'),
            'body_encoding' => $this->scalar($row, 'body_encoding'),
            'request_id' => $this->scalar($row, 'request_id'),
            'trace_id' => $this->scalar($row, 'trace_id'),
            'schema_version' => $this->scalar($row, 'schema_version'),
            'completed_at' => $this->utcTimestamp($row, 'completed_at'),
            'created_at' => $this->utcTimestamp($row, 'created_at'),
            'updated_at' => $this->utcTimestamp($row, 'updated_at'),
            'expires_at' => $this->utcTimestamp($row, 'expires_at'),
            'metadata' => $this->metadata($row['metadata'] ?? null),
        ];
    }

    /**
     * The database stores UTC wall-clock time without a timezone. The wire
     * format truncates any fractional seconds to keep one precision.
     *
     * @param  array<string, mixed>  $row
     */
    private function utcTimestamp(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        if (! is_string($value)) {
            return null;
        }

        $format = str_contains($value, '.') ? '!Y-m-d H:i:s.u' : '!Y-m-d H:i:s';
        $timestamp = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));

        return $timestamp === false ? null : $timestamp->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * The fleet export contract allows only scalar or null cells, so the metadata
     * object travels as one JSON string. Re-encoding gives every storage engine
     * the same compact text, whatever spacing its JSON column returns.
     */
    private function metadata(mixed $value): ?string
    {
        $decoded = is_string($value) ? json_decode($value) : null;

        return $decoded instanceof stdClass
            ? json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function scalar(array $row, string $column): string|int|float|bool|null
    {
        $value = $row[$column] ?? null;

        return is_scalar($value) ? $value : null;
    }

    /**
     * Cache entries expire by TTL. Laravel's cache API cannot enumerate replay
     * entries by subject, so the inventory includes the store with no rows.
     *
     * @param  list<array<string, scalar|null>>  $rows
     * @return array<string, array{basis: 'provided'|'observed', rows: list<array<string, scalar|null>>}>
     */
    private function stores(array $rows): array
    {
        return [
            IdempotencyRecord::TABLE_NAME => ['basis' => 'observed', 'rows' => $rows],
            'cache:'.$this->cacheName => ['basis' => 'observed', 'rows' => []],
        ];
    }
}
