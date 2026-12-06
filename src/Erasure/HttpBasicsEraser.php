<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Erasure;

use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDOException;
use Qiick\HttpBasics\Events\SubjectErasedEvent;
use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;
use Qiick\HttpBasics\Idempotency\SealedKeyMarker;
use RuntimeException;
use Throwable;

/**
 * @api Erases database-backed idempotency data using the fleet subject contract.
 *
 * The product revokes access before calling this eraser. Matching uses ownership
 * columns because an opaque bucket cannot safely identify its subject or organisation.
 * Both modes leave a non-personal tombstone until the row expires, so a retry of an
 * erased key that still reaches the store is refused instead of run again.
 */
final class HttpBasicsEraser
{
    public const string DELETE = 'delete';

    public const string ANONYMISE = 'anonymise';

    // Line coverage never reaches a constant declaration, so Pest reports its mutants
    // as uncovered; the tests cover the code that uses them.
    private const int CHUNK_SIZE = 250; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    private const int SEAL_FORGET_ATTEMPTS = 2; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public function __construct(
        private readonly Dispatcher $events,
        private readonly Store $cache,
        private readonly string $cacheName,
        private readonly string $table,
        private readonly ?Connection $connection,
        private readonly ?Connection $cacheTransactionConnection = null,
    ) {}

    /**
     * A caller-owned transaction gets provisional seal counts. The post-commit event carries the final counts.
     *
     * @param  array<array-key, mixed>  $publicIds  principal and credential UUIDs from the product snapshot
     * @param  array<array-key, mixed>  $identifiers  free-text identifiers, validated but never searched across owners
     *
     * @throws InvalidArgumentException for malformed subject arguments
     * @throws OrganisationScopeUnsupportedException when the cache-only store cannot filter by organisation
     */
    public function erase(
        string $userId,
        string $userPublicId,
        string $mode,
        array $publicIds = [],
        array $identifiers = [],
        ?string $organisationId = null,
        bool $dryRun = false,
    ): ErasureReportData {
        $credentialPublicIds = $this->validatedPublicIds($userPublicId, $mode, $publicIds, $identifiers);
        $organisationId = $this->normalizeOrganisationId($organisationId);
        $connection = $this->connection;

        if ($connection === null) {
            return $this->eraseFromCacheOnly($mode, $organisationId, $dryRun);
        }

        return $this->eraseFromDatabase($connection, $userId, $credentialPublicIds, $organisationId, $mode, $dryRun);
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

    /** Cache-only stores cannot filter by owner, so only a global retention count is honest. */
    private function eraseFromCacheOnly(string $mode, ?string $organisationId, bool $dryRun): ErasureReportData
    {
        if ($organisationId !== null) {
            throw new OrganisationScopeUnsupportedException('Organisation-scoped erasure requires database-backed idempotency.');
        }

        // One retained store, since individual entries cannot be counted by subject.
        $report = $this->report($mode, $dryRun, keptCache: 1);

        if ($dryRun) {
            return $report;
        }

        $callerConnection = $this->cacheTransactionConnection;

        if ($callerConnection !== null && $callerConnection->transactionLevel() > 0) {
            $callerConnection->afterCommit(fn () => $this->dispatchErased($report));
        } else {
            $this->dispatchErased($report);
        }

        return $report;
    }

    /**
     * @param  list<string>  $credentialPublicIds
     */
    private function eraseFromDatabase(
        Connection $connection,
        string $userId,
        array $credentialPublicIds,
        ?string $organisationId,
        string $mode,
        bool $dryRun,
    ): ErasureReportData {
        $committedReport = null;

        try {
            $report = $connection->transaction(function () use ($connection, $userId, $credentialPublicIds, $organisationId, $mode, $dryRun, &$committedReport): ErasureReportData {
                $subjectRows = $this->subjectRows($connection, $userId, $credentialPublicIds, $organisationId, $dryRun);
                $changedRows = 0;
                $sealedKeys = [];

                $subjectRows->select(['id', 'bucket', 'key_hash'])->chunkById(
                    self::CHUNK_SIZE,
                    function ($rows) use ($connection, $dryRun, &$changedRows, &$sealedKeys): void {
                        $this->eraseChunk($connection, $rows, $dryRun, $changedRows, $sealedKeys);
                    },
                );

                $report = $this->report($mode, $dryRun, $changedRows, count($sealedKeys));

                if (! $dryRun) {
                    $connection->afterCommit(function () use ($mode, $changedRows, $sealedKeys, &$committedReport): void {
                        $committedReport = $this->finalizeSealCleanup($mode, $changedRows, $sealedKeys);

                        $this->dispatchErased($committedReport);
                    });
                }

                return $report;
            });
        } catch (PDOException) {
            // Query exceptions embed the bindings. Never chain or report those values.
            throw new RuntimeException('Failed to erase database idempotency records.');
        }

        return $committedReport ?? $report;
    }

    /**
     * @param  list<string>  $credentialPublicIds
     */
    private function subjectRows(
        Connection $connection,
        string $userId,
        array $credentialPublicIds,
        ?string $organisationId,
        bool $dryRun,
    ): Builder {
        $query = $connection->table($this->table)
            ->where(static fn (Builder $builder): Builder => $builder->where('user_id', $userId)->orWhereIn('credential_public_id', $credentialPublicIds));

        if ($organisationId !== null) {
            $query->where('organisation_id', $organisationId);
        }

        if (! $dryRun) {
            $query->lockForUpdate();
        }

        return $query;
    }

    /**
     * @param  iterable<\stdClass>  $rows
     * @param  list<string>  $sealedKeys
     */
    private function eraseChunk(
        Connection $connection,
        iterable $rows,
        bool $dryRun,
        int &$changedRows,
        array &$sealedKeys,
    ): void {
        $tombstoneHashesById = [];

        foreach ($rows as $row) {
            $record = (array) $row;
            $recordId = $record['id'] ?? null;

            if (! is_numeric($recordId)) {
                continue;
            }

            $bucket = is_string($record['bucket'] ?? null) ? $record['bucket'] : '';
            $keyHash = is_string($record['key_hash'] ?? null) ? $record['key_hash'] : '';
            // A key hash this release cannot read keeps blocking its whole bucket, as the row did.
            $tombstoneHashes = IdempotencyScopeData::isReadableKeyHash($keyHash)
                ? IdempotencyScopeData::tombstoneHashes($bucket, $keyHash)
                : IdempotencyScopeData::bucketTombstoneHashes($bucket);

            // Writes need the active APP_KEY: previous keys only match tombstones written before a
            // rotation, and one written under them could not be found once they are retired.
            $activeAppKey = config('app.key');

            if (! is_string($activeAppKey) || $activeAppKey === '' || $tombstoneHashes === []) {
                throw new RuntimeException('Erasing idempotency records requires APP_KEY.');
            }

            $tombstoneHashesById[(int) $recordId] = $tombstoneHashes[0];

            // Null for a key_hash form this release does not know: the row is still erased, its seal expires with cache_ttl.
            $sealedKey = SealedKeyMarker::key($bucket, $keyHash);

            if ($sealedKey !== null && $this->hasSeal($sealedKey)) {
                $sealedKeys[] = $sealedKey;
            }
        }

        if ($dryRun) {
            $changedRows += count($tombstoneHashesById);

            return;
        }

        // Both modes keep a tombstone until expires_at instead of the row: without
        // it a retry of the same bucket and key would run the operation again. It
        // holds no personal value: no bucket, and an HMAC keyed with the app key, so
        // stored data and guessable buckets or keys alone cannot link it to anyone.
        // Prune removes it with the other expired rows.
        foreach ($tombstoneHashesById as $recordId => $tombstoneHash) {
            $changedRows += $connection->table($this->table)->where('id', $recordId)->update([
                'public_id' => null,
                'bucket' => null,
                'user_id' => null,
                'organisation_id' => null,
                'credential_public_id' => null,
                'key_hash' => $tombstoneHash,
                'path' => '',
                'fingerprint' => '',
                'lease' => '',
                'status' => 'completed',
                'status_code' => null,
                'headers_json' => null,
                'body' => null,
                'request_id' => null,
                'trace_id' => null,
                'metadata' => null,
            ]);
        }
    }

    /**
     * @param  list<string>  $sealedKeys
     */
    private function finalizeSealCleanup(string $mode, int $changedRows, array $sealedKeys): ErasureReportData
    {
        $deletedSeals = 0;

        foreach ($sealedKeys as $sealedKey) {
            if ($this->canForgetSeal($sealedKey)) {
                $deletedSeals++;
            }
        }

        return $this->report($mode, false, $changedRows, $deletedSeals, count($sealedKeys) - $deletedSeals);
    }

    /**
     * @param  array<array-key, mixed>  $publicIds
     * @param  array<array-key, mixed>  $identifiers
     * @return list<string>
     */
    private function validatedPublicIds(string $userPublicId, string $mode, array $publicIds, array $identifiers): array
    {
        if (! in_array($mode, [self::DELETE, self::ANONYMISE], true)) {
            throw new InvalidArgumentException('Invalid erasure mode.');
        }

        $credentialPublicIds = [];

        foreach ([$userPublicId, ...$publicIds] as $publicId) {
            if (! is_string($publicId) || ! Str::isUuid($publicId)) {
                throw new InvalidArgumentException('Erasure public identifiers must be UUIDs.');
            }

            $credentialPublicIds[] = strtolower($publicId);
        }

        foreach ($identifiers as $identifier) {
            if (! is_string($identifier) || trim($identifier) === '') {
                throw new InvalidArgumentException('Erasure identifiers must be non-empty strings.');
            }
        }

        return $credentialPublicIds;
    }

    private function hasSeal(string $sealedKey): bool
    {
        try {
            // Going through the repository would dispatch cache events carrying the key.
            return $this->cache->get($sealedKey) === true;
        } catch (Throwable) {
            throw new RuntimeException('Failed to inspect idempotency seals for erasure.');
        }
    }

    /** Attempts to delete the seal from the configured cache after the database commits. */
    private function canForgetSeal(string $sealedKey): bool
    {
        for ($attempt = 0; $attempt < self::SEAL_FORGET_ATTEMPTS; $attempt++) {
            try {
                if ($this->cache->forget($sealedKey) || ! $this->hasSeal($sealedKey)) {
                    return true;
                }
            } catch (Throwable) {
                // Retry a transient failure without exposing the key through the driver exception.
            }
        }

        // A persistently unavailable cache still expires seals by TTL. Keep processing the other keys.
        return false;
    }

    private function dispatchErased(ErasureReportData $report): void
    {
        try {
            $this->events->dispatch(new SubjectErasedEvent($report));
        } catch (Throwable) {
            throw new RuntimeException('Failed to dispatch the committed idempotency erasure event.');
        }
    }

    private function report(string $mode, bool $dryRun, int $changedRows = 0, int $deletedSeals = 0, int $keptCache = 0): ErasureReportData
    {
        return new ErasureReportData('qiick/laravel-http-basics', $mode, $dryRun, [
            $this->table => [
                'deleted' => $mode === self::DELETE ? $changedRows : 0,
                'anonymised' => $mode === self::ANONYMISE ? $changedRows : 0,
                'kept' => 0,
                'reason' => null,
            ],
            'cache:'.$this->cacheName => [
                'deleted' => $deletedSeals,
                'anonymised' => 0,
                'kept' => $keptCache,
                'reason' => $keptCache > 0 ? 'cache_ttl' : null,
            ],
        ]);
    }
}
