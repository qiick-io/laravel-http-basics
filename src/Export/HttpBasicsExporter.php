<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Export;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Qiick\HttpBasics\Erasure\OrganisationScopeUnsupportedException;
use Qiick\HttpBasics\Idempotency\IdempotencyRecord;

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
     */
    public function export(
        string $userId,
        string $userPublicId,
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
            ->where(static fn (Builder $builder): Builder => $builder->where('user_id', $userId)->orWhereIn('credential_public_id', $credentialPublicIds))
            // PostgreSQL returns rows in no guaranteed order; an export must be reproducible.
            ->orderBy('id');

        if ($organisationId !== null) {
            $query->where('organisation_id', $organisationId);
        }

        $rows = [];

        foreach ($query->get() as $row) {
            $values = $this->rowValues($row);
            $rows[] = $this->isOwnedBySubject($values, $userId)
                ? $this->exportRow($values)
                : $this->referenceRow($values);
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
            'completed_at' => $this->scalar($row, 'completed_at'),
            'created_at' => $this->scalar($row, 'created_at'),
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
            'bucket_version' => $this->scalar($row, 'bucket_version'),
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
            'completed_at' => $this->scalar($row, 'completed_at'),
            'created_at' => $this->scalar($row, 'created_at'),
            'updated_at' => $this->scalar($row, 'updated_at'),
            'expires_at' => $this->scalar($row, 'expires_at'),
            'metadata' => $this->scalar($row, 'metadata'),
        ];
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
     * Sealed cache markers are keyed by irreversible hashes and carry only a
     * boolean, so they hold no subject-readable value. The store stays in the
     * document because the eraser's store inventory includes it; TTL is its
     * retention mechanism.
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
