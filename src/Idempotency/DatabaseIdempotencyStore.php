<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

use DateTimeImmutable;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use JsonException;
use Qiick\HttpBasics\Contracts\IdempotencyStoreContract;

/**
 * @api Database-backed idempotency store; cache is used only for cross-request locks.
 *
 * Fail-closed on complete: a failed write or encoding after the handler seals the row as
 * completed-without-body so a retry never re-runs the handler (NotReplayable).
 */
final class DatabaseIdempotencyStore implements IdempotencyStoreContract
{
    private const int SCHEMA_VERSION = 1;

    /** Header values are base64: JSON cannot hold bytes that are not valid UTF-8. */
    private const int BASE64_HEADERS_SCHEMA_VERSION = 2;

    private const string BODY_ENCODING = 'utf-8';

    private const string NUL_SAFE_BODY_ENCODING = 'base64';

    private const string LOCK_SUFFIX = ':lock';

    private LockProvider $locks;

    private SealedKeyMarker $sealedKeys;

    public function __construct(
        private ConnectionInterface $connection,
        private CacheRepository $cache,
        private string $table,
        private int $ttlSeconds,
        private int $lockTtlSeconds,
        private int $staleAfterSeconds,
    ) {
        $store = $cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new \InvalidArgumentException('The cache store must support atomic locks.');
        }

        $this->locks = $store;
        $this->sealedKeys = new SealedKeyMarker($cache, $ttlSeconds);
    }

    public function claim(
        IdempotencyScopeData $scope,
        #[\SensitiveParameter]
        string $key,
        string $fingerprint,
        DateTimeImmutable $now,
        IdempotencyContextData $context,
    ): IdempotencyClaimData {
        // A fingerprint this release cannot compute is never written as a claim.
        if (! Fingerprinter::isReadable($fingerprint)) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
        }

        // A live completed row answers before contending for the lock.
        $existing = $this->findRow($scope->bucket, $key);
        $settled = $this->settledClaim($existing, $fingerprint, $scope, $key, $now);

        if ($settled !== null) {
            return $settled;
        }

        // After the row: a late seal of an earlier claimant never hides a completed replacement.
        if ($this->sealedKeys->isMarked($scope, $key)) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
        }

        $lease = bin2hex(random_bytes(32));

        if (! $this->acquireLock($scope, $key, $lease)) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::Conflict, null, null, $scope, $key);
        }

        try {
            $claim = $this->claimUnderLock($scope, $key, $fingerprint, $now, $context, $lease);
        } catch (IdempotencyStoreException $exception) {
            // Request fails closed either way; releasing spares retries the lock_ttl wait.
            $this->releaseLock($scope, $key, $lease);

            throw $exception;
        }

        // A new claim keeps the lock until complete(), seal or abandon releases it.
        if ($claim->outcome !== ClaimOutcomeEnum::New) {
            $this->releaseLock($scope, $key, $lease);
        }

        return $claim;
    }

    /**
     * Re-reads the key under the lock, where another request may have sealed or
     * finished it since the first look.
     */
    private function claimUnderLock(
        IdempotencyScopeData $scope,
        #[\SensitiveParameter]
        string $key,
        string $fingerprint,
        DateTimeImmutable $now,
        IdempotencyContextData $context,
        #[\SensitiveParameter]
        string $lease,
    ): IdempotencyClaimData {
        $existing = $this->findRow($scope->bucket, $key);
        $settled = $this->settledClaim($existing, $fingerprint, $scope, $key, $now);

        if ($settled !== null) {
            return $settled;
        }

        if ($this->sealedKeys->isMarked($scope, $key)) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
        }

        if ($existing !== null && $this->isInFlight($existing, $now)) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::Conflict, null, null, $scope, $key);
        }

        // This key may live in an unreadable row of the bucket, on every path that writes a claim.
        if ($this->hasUnreadableLiveRow($scope->bucket, $now)) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::Conflict, null, null, $scope, $key);
        }

        // The takeover lost a race (an erasure tombstoned the row, or another claim took it): never run.
        if (! $this->writeClaim($scope, $key, $fingerprint, $now, $context, $lease, $existing)) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::Conflict, null, null, $scope, $key);
        }

        return new IdempotencyClaimData(ClaimOutcomeEnum::New, null, $lease, $scope, $key);
    }

    /**
     * @return array<string, mixed>
     */
    private function claimedColumns(
        IdempotencyScopeData $scope,
        string $fingerprint,
        #[\SensitiveParameter]
        string $lease,
        DateTimeImmutable $utcNow,
        IdempotencyContextData $context,
    ): array {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'body_encoding' => self::BODY_ENCODING,
            'fingerprint' => $fingerprint,
            'lease' => $lease,
            'status' => 'in_progress',
            'key_format' => $context->keyFormat->value,
            'fingerprint_version' => $context->fingerprintVersion,
            'request_id' => $context->requestId,
            'trace_id' => $context->traceId,
            'credential_public_id' => $context->credentialPublicId === null ? null : strtolower($context->credentialPublicId),
            'user_id' => $context->userId,
            'organisation_id' => $context->organisationId,
            'metadata' => $context->metadata === [] ? null : json_encode($context->metadata, JSON_THROW_ON_ERROR),
            // A row describes one operation: a takeover (expired or stale row, possibly
            // from another route) gets its own public id, method, path and start time.
            'public_id' => Str::uuid7($utcNow)->toString(),
            'method' => $scope->method,
            'path' => $scope->path,
            'created_at' => $utcNow,
            'updated_at' => $utcNow,
            'expires_at' => $this->expiresAt($utcNow),
        ];
    }

    /**
     * Inserts a first claim, or takes the row over only while it is exactly the row
     * read under the lock: the same id, bucket, key hash, lease and status. The eraser does
     * not share the cache lock, so it may tombstone the row (new key hash, empty
     * lease) between the read and this write; a takeover that matches no row then
     * reports false instead of reviving the erased claim. A duplicate insert fails
     * on the unique (bucket, key_hash) index.
     *
     * @param  array<mixed>|null  $existing  the row found under the lock, null for a first claim
     * @return bool false when the row changed since it was read
     *
     * @throws IdempotencyStoreException when the write fails
     */
    private function writeClaim(
        IdempotencyScopeData $scope,
        #[\SensitiveParameter]
        string $key,
        string $fingerprint,
        DateTimeImmutable $now,
        IdempotencyContextData $context,
        #[\SensitiveParameter]
        string $lease,
        #[\SensitiveParameter]
        ?array $existing,
    ): bool {
        // A takeover of an expired tombstone gives the row its bucket and key back.
        $claimedColumns = $this->claimedColumns($scope, $fingerprint, $lease, $this->utc($now), $context)
            + ['bucket' => $scope->bucket, 'key_hash' => IdempotencyScopeData::keyHash($key)];

        try {
            if ($existing === null) {
                $this->connection->table($this->table)->insert($claimedColumns);

                return true;
            }

            $existingBucket = $existing['bucket'] ?? null;

            // Taking over must also drop the old operation's payload.
            return $this->connection->table($this->table)
                ->where('id', $existing['id'] ?? null)
                ->where('key_hash', $existing['key_hash'] ?? null)
                ->where('lease', $existing['lease'] ?? null)
                // The owner may have completed under the same lease since the read: never replace that.
                ->where('status', $existing['status'] ?? null)
                ->where(static fn (Builder $query): Builder => $existingBucket === null ? $query->whereNull('bucket') : $query->where('bucket', $existingBucket))
                ->update($claimedColumns + [
                    'status_code' => null,
                    'headers_json' => null,
                    'body' => null,
                    'completed_at' => null,
                ]) === 1;
        } catch (QueryException) {
            // Query exceptions can include interpolated bindings, including the lease.
            throw new IdempotencyStoreException('Failed to write idempotency marker.');
        }
    }

    public function complete(
        #[\SensitiveParameter]
        IdempotencyClaimData $claim,
        #[\SensitiveParameter]
        ReplayableResponseData $response,
        DateTimeImmutable $now,
    ): void {
        $lease = $this->leaseToFinish($claim, 'Cannot complete a claim that is not new.');

        // pdo_pgsql cuts a text parameter at its first NUL byte without an error.
        $hasNulByte = str_contains($response->body, "\0");
        $hasUtf8Headers = mb_check_encoding($response->headers, 'UTF-8');
        $headers = $hasUtf8Headers ? $response->headers : array_map(base64_encode(...), $response->headers);

        try {
            $updated = $this->finishInProgressRow($claim, $lease, $now, [
                'status_code' => $response->status,
                'schema_version' => $hasUtf8Headers ? self::SCHEMA_VERSION : self::BASE64_HEADERS_SCHEMA_VERSION,
                'headers_json' => json_encode($headers, JSON_THROW_ON_ERROR),
                'body' => $hasNulByte ? base64_encode($response->body) : $response->body,
                'body_encoding' => $hasNulByte ? self::NUL_SAFE_BODY_ENCODING : self::BODY_ENCODING,
            ]);
        } catch (QueryException|JsonException) {
            try {
                $this->sealUnreplayable($claim, $now);
            } catch (IdempotencyStoreException $sealFailure) {
                throw new IdempotencyStoreException('Failed to persist idempotent response and to seal it unreplayable.', previous: $sealFailure);
            }

            // The database exception can also include the original response bytes.
            throw new IdempotencyStoreException('Failed to persist idempotent response; sealed unreplayable.');
        }

        if ($updated !== 1) {
            throw new IdempotencyStoreException('Idempotency lease mismatch on complete.');
        }

        $this->releaseLock($claim->scope, $claim->key, $lease);
    }

    /**
     * Marks the row completed with a null status_code, the "handler ran, response
     * not stored" marker that {@see settledClaim()} answers with NotReplayable.
     */
    public function sealUnreplayable(#[\SensitiveParameter] IdempotencyClaimData $claim, DateTimeImmutable $now): void
    {
        $lease = $this->leaseToFinish($claim, 'Cannot seal a claim that is not new.');

        try {
            $updated = $this->finishInProgressRow($claim, $lease, $now, [
                'status_code' => null,
                'headers_json' => null,
                'body' => null,
            ]);
        } catch (QueryException) {
            // The row stays in progress; the cache marker keeps a stale takeover from re-running.
            if (! $this->sealedKeys->mark($claim->scope, $claim->key)) {
                throw new IdempotencyStoreException('Failed to seal unreplayable marker.');
            }

            $this->releaseLock($claim->scope, $claim->key, $lease);

            return;
        }

        // Exactly one row must match the lease; 0 and >1 both fail closed.
        if ($updated !== 1) {
            throw new IdempotencyStoreException('Idempotency lease mismatch on seal.');
        }

        $this->releaseLock($claim->scope, $claim->key, $lease);
    }

    public function abandon(#[\SensitiveParameter] IdempotencyClaimData $claim, DateTimeImmutable $now): void
    {
        // Nothing of ours to clear: skip the database round trip entirely.
        if ($claim->outcome !== ClaimOutcomeEnum::New || $claim->lease === null || $claim->lease === '') {
            return;
        }

        try {
            $this->connection->table($this->table)
                ->where('bucket', $claim->scope->bucket)
                ->where('key_hash', IdempotencyScopeData::keyHash($claim->key))
                ->where('lease', $claim->lease)
                ->where('status', 'in_progress')
                ->delete();
        } catch (QueryException) {
            // Best-effort clear; caller is already failing.
        }

        $this->releaseLock($claim->scope, $claim->key, $claim->lease);
    }

    private function utc(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'));
    }

    private function expiresAt(DateTimeImmutable $utcNow): DateTimeImmutable
    {
        return $utcNow->setTimestamp($utcNow->getTimestamp() + $this->ttlSeconds);
    }

    private function lockKey(IdempotencyScopeData $scope, #[\SensitiveParameter] string $key): string
    {
        return $scope->cacheKey($key).self::LOCK_SUFFIX;
    }

    /**
     * @return bool false when another request holds the lock
     *
     * @throws IdempotencyStoreException when the lock backend fails
     */
    private function acquireLock(
        IdempotencyScopeData $scope,
        #[\SensitiveParameter]
        string $key,
        #[\SensitiveParameter]
        string $owner,
    ): bool {
        try {
            return $this->locks->lock($this->lockKey($scope, $key), $this->lockTtlSeconds, $owner)->get() === true;
        } catch (\Throwable) {
            throw new IdempotencyStoreException('Failed to acquire idempotency lock.');
        }
    }

    /**
     * Best effort: an unreleased lock runs out after lock_ttl_seconds, and failing to
     * release it must not turn finished work into an error.
     */
    private function releaseLock(
        IdempotencyScopeData $scope,
        #[\SensitiveParameter]
        string $key,
        #[\SensitiveParameter]
        string $owner,
    ): void {
        try {
            $this->locks->restoreLock($this->lockKey($scope, $key), $owner)->release();
        } catch (\Throwable) {
            // The lock expires on its own.
        }
    }

    /**
     * The row of this key, or the tombstone erasure left of it.
     *
     * @return array<mixed>|null
     *
     * @throws IdempotencyStoreException when the read fails
     */
    private function findRow(string $bucket, #[\SensitiveParameter] string $key): ?array
    {
        $keyHash = IdempotencyScopeData::keyHash($key);

        try {
            $row = $this->connection->table($this->table)
                ->where(static fn (Builder $query): Builder => $query->where('bucket', $bucket)->where('key_hash', $keyHash))
                ->orWhere(static fn (Builder $query): Builder => $query->whereNull('bucket')->whereIn('key_hash', IdempotencyScopeData::tombstoneHashes($bucket, $keyHash)))
                ->first();
        } catch (QueryException) {
            throw new IdempotencyStoreException('Failed to read idempotency marker.');
        }

        return is_object($row) ? get_object_vars($row) : null;
    }

    /**
     * Whether the bucket holds a live row whose `key_hash` is not in the current
     * form (a newer release wrote it before an unsupported rollback), or the bucket
     * tombstone erasure left of such a row. Either may be this very key, so new
     * claims in the bucket wait for it to expire rather than run the operation a
     * second time (fail closed).
     *
     * @throws IdempotencyStoreException when the read fails
     */
    private function hasUnreadableLiveRow(string $bucket, DateTimeImmutable $now): bool
    {
        try {
            $unreadable = $this->connection->table($this->table)
                ->where('bucket', $bucket)
                ->where('is_v2_key_hash', false)
                ->where('expires_at', '>', $this->utc($now));

            // Keep each side of the check on its own index, including on SQLite
            // where the combined OR could use only the shared bucket prefix.
            $erased = $this->connection->table($this->table)
                ->whereNull('bucket')
                ->whereIn('key_hash', IdempotencyScopeData::bucketTombstoneHashes($bucket))
                ->where('expires_at', '>', $this->utc($now));

            return $unreadable->exists() || $erased->exists();
        } catch (QueryException) {
            throw new IdempotencyStoreException('Failed to read idempotency marker.');
        }
    }

    /**
     * @throws IdempotencyStoreException when the claim does not own a lease
     */
    private function leaseToFinish(#[\SensitiveParameter] IdempotencyClaimData $claim, string $notNewMessage): string
    {
        if ($claim->outcome !== ClaimOutcomeEnum::New) {
            throw new IdempotencyStoreException($notNewMessage);
        }

        if ($claim->lease === null || $claim->lease === '') {
            throw new IdempotencyStoreException('Missing lease on idempotency claim.');
        }

        return $claim->lease;
    }

    /**
     * Completes the row only while it is still in progress under this lease, so a
     * request whose stale row was taken over can never overwrite the new owner.
     *
     * @param  array{status_code: int|null, headers_json: string|null, body: string|null, body_encoding?: string, schema_version?: int}  $payloadColumns
     * @return int rows updated
     */
    private function finishInProgressRow(
        #[\SensitiveParameter]
        IdempotencyClaimData $claim,
        #[\SensitiveParameter]
        string $lease,
        DateTimeImmutable $now,
        #[\SensitiveParameter]
        array $payloadColumns,
    ): int {
        $utcNow = $this->utc($now);

        return $this->connection->table($this->table)
            ->where('bucket', $claim->scope->bucket)
            ->where('key_hash', IdempotencyScopeData::keyHash($claim->key))
            ->where('lease', $lease)
            ->where('status', 'in_progress')
            ->update([
                'status' => 'completed',
                'completed_at' => $utcNow,
                'updated_at' => $utcNow,
                'expires_at' => $this->expiresAt($utcNow),
            ] + $payloadColumns);
    }

    /**
     * @param  array<mixed>  $row
     */
    private function isExpired(#[\SensitiveParameter] array $row, DateTimeImmutable $now): bool
    {
        $expiresAt = $this->timestampValue($row['expires_at'] ?? null);

        return $expiresAt !== null && $expiresAt < $now->getTimestamp();
    }

    /**
     * An in-progress row blocks new claims until it goes stale (its owner died).
     *
     * @param  array<mixed>  $row
     */
    private function isInFlight(#[\SensitiveParameter] array $row, DateTimeImmutable $now): bool
    {
        if (($row['status'] ?? null) !== 'in_progress') {
            return false;
        }

        // updated_at wins; created_at is the documented fallback. Unreadable means stale.
        $startedAt = $this->timestampValue($row['updated_at'] ?? $row['created_at'] ?? null);

        return $startedAt !== null && $now->getTimestamp() - $startedAt < $this->staleAfterSeconds;
    }

    /**
     * The final answer a live completed row gives, or null when the key may be
     * claimed (no row, a row still in progress, or an expired completed row).
     *
     * @param  array<mixed>|null  $row
     */
    private function settledClaim(
        #[\SensitiveParameter]
        ?array $row,
        string $fingerprint,
        IdempotencyScopeData $scope,
        #[\SensitiveParameter]
        string $key,
        DateTimeImmutable $now,
    ): ?IdempotencyClaimData {
        if ($row === null || $this->isExpired($row, $now)) {
            return null;
        }

        $version = $row['schema_version'] ?? null;
        $hasBase64Headers = in_array($version, [self::BASE64_HEADERS_SCHEMA_VERSION, (string) self::BASE64_HEADERS_SCHEMA_VERSION], true);

        if ((! $hasBase64Headers && ! in_array($version, [self::SCHEMA_VERSION, (string) self::SCHEMA_VERSION], true))
            || ! in_array($row['body_encoding'] ?? null, [self::BODY_ENCODING, self::NUL_SAFE_BODY_ENCODING], true)) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
        }

        // A fingerprint form this release cannot compute, on a completed row or on an
        // in-progress one whose handler may have run: never replay, never take over.
        $isSameRequest = Fingerprinter::matchesStored($fingerprint, $row['fingerprint'] ?? null);

        if ($isSameRequest === null) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
        }

        if (($row['status'] ?? null) !== 'completed') {
            return null;
        }

        $status = $row['status_code'] ?? null;

        // A completed row without a status code means the handler ran but the response
        // could not be stored (sealed): never re-execute (issue #123).
        if (! is_numeric($status)) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
        }

        if (! $isSameRequest) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::Mismatch, null, null, $scope, $key);
        }

        $headersJson = $row['headers_json'] ?? null;
        $decodedHeaders = is_string($headersJson) ? json_decode($headersJson, true) : null;
        $headers = is_array($decodedHeaders) ? $this->headersValue($decodedHeaders) : [];
        $body = is_string($row['body'] ?? null) ? $row['body'] : '';

        if ($row['body_encoding'] === self::NUL_SAFE_BODY_ENCODING) {
            $body = base64_decode($body, true);

            if ($body === false) {
                return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
            }
        }

        if ($hasBase64Headers) {
            foreach ($headers as $name => $value) {
                $decodedValue = base64_decode($value, true);

                if ($decodedValue === false) {
                    return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
                }

                $headers[$name] = $decodedValue;
            }
        }

        $replay = new ReplayableResponseData((int) $status, $headers, $body);

        return new IdempotencyClaimData(ClaimOutcomeEnum::Replay, $replay, null, $scope, $key);
    }

    /**
     * @param  array<mixed, mixed>  $headers
     * @return array<string, string>
     */
    private function headersValue(#[\SensitiveParameter] array $headers): array
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            if (! is_string($name)) {
                continue;
            }

            if (is_string($value)) {
                $normalized[$name] = $value;

                continue;
            }

            if (is_array($value)) {
                $normalized[$name] = implode(', ', array_map(
                    static fn (mixed $part): string => is_scalar($part) ? (string) $part : '',
                    $value,
                ));
            }
        }

        return $normalized;
    }

    /**
     * Columns hold UTC wall-clock; strtotime() would read them in app.timezone.
     */
    private function timestampValue(mixed $timestamp): ?int
    {
        if (! is_string($timestamp)) {
            return null;
        }

        try {
            return (new DateTimeImmutable($timestamp, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }
}
