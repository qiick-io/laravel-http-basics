<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

use DateTimeImmutable;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use Qiick\HttpBasics\Contracts\IdempotencyStoreContract;

/**
 * @api Cache-backed idempotency store with driver-native locks.
 */
final class CacheIdempotencyStore implements IdempotencyStoreContract
{
    private const string LOCK_SUFFIX = ':lock';

    private const int PAYLOAD_VERSION = 1;

    private LockProvider $locks;

    private SealedKeyMarker $sealedKeys;

    public function __construct(
        private Repository $cache,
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

        $recordKey = $scope->cacheKey($key);
        $existing = $this->liveRecord($recordKey, $now);

        if ($existing !== null) {
            $completed = $this->claimFromCompleted($existing, $fingerprint, $scope, $key);

            if ($completed !== null) {
                return $completed;
            }
        }

        // After the record: a late seal of an earlier claimant never hides a completed replacement.
        if ($this->sealedKeys->isMarked($scope, $key)) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
        }

        $lease = bin2hex(random_bytes(32));

        if (! $this->acquireLock($recordKey, $lease)) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::Conflict, null, null, $scope, $key);
        }

        try {
            $settled = $this->settledUnderLock($scope, $key, $fingerprint, $now);
        } catch (IdempotencyStoreException $exception) {
            $this->releaseLock($recordKey, $lease);

            throw $exception;
        }

        if ($settled !== null) {
            $this->releaseLock($recordKey, $lease);

            return $settled;
        }

        $this->storeMarker($recordKey, $fingerprint, $lease, $now);

        return new IdempotencyClaimData(ClaimOutcomeEnum::New, null, $lease, $scope, $key);
    }

    /** Without a stored marker nothing proves the claim: never let the handler run. */
    private function storeMarker(
        string $recordKey,
        string $fingerprint,
        #[\SensitiveParameter]
        string $lease,
        DateTimeImmutable $now,
    ): void {
        $marker = [
            // Payload format version, as schema_version is for the database row.
            'v' => self::PAYLOAD_VERSION,
            'fingerprint' => $fingerprint,
            'lease' => $lease,
            'status' => 'in_progress',
            'started_at' => $now->getTimestamp(),
            'expires_at' => $now->getTimestamp() + $this->ttlSeconds,
        ];

        try {
            $isStored = $this->cache->put($recordKey, $marker, $this->ttlSeconds);
        } catch (\Throwable) {
            $isStored = false;
        }

        if ($isStored) {
            return;
        }

        $this->releaseLock($recordKey, $lease);

        // The backend cause can contain the marker, including its lease.
        throw new IdempotencyStoreException('Failed to write idempotency marker.');
    }

    public function complete(
        #[\SensitiveParameter]
        IdempotencyClaimData $claim,
        #[\SensitiveParameter]
        ReplayableResponseData $response,
        DateTimeImmutable $now,
    ): void {
        if ($claim->outcome !== ClaimOutcomeEnum::New) {
            throw new IdempotencyStoreException('Cannot complete a claim that is not new.');
        }

        if (! $this->hasLease($claim)) {
            throw new IdempotencyStoreException('Missing lease on idempotency claim.');
        }

        $recordKey = $claim->scope->cacheKey($claim->key);

        try {
            $existing = $this->read($recordKey);
        } catch (IdempotencyStoreException) {
            $this->failComplete($claim, $now);
        }

        if ($existing === null) {
            $this->failComplete($claim, $now);
        }

        if (! is_array($existing) || ($existing['lease'] ?? null) !== $claim->lease) {
            throw new IdempotencyStoreException('Idempotency lease mismatch on complete.');
        }

        $payload = $this->completedRecord($existing, $claim, $now, $response->status, $response->headers, $response->body);

        try {
            $written = $this->cache->put($recordKey, $payload, $this->ttlSeconds);
        } catch (\Throwable) {
            $this->failComplete($claim, $now);
        }

        if ($written === false) {
            $this->failComplete($claim, $now);
        }

        $this->releaseLock($recordKey, $claim->lease);
    }

    public function sealUnreplayable(#[\SensitiveParameter] IdempotencyClaimData $claim, DateTimeImmutable $now): void
    {
        if ($claim->outcome !== ClaimOutcomeEnum::New) {
            throw new IdempotencyStoreException('Cannot seal a claim that is not new.');
        }

        if (! $this->hasLease($claim)) {
            throw new IdempotencyStoreException('Missing lease on idempotency claim.');
        }

        $recordKey = $claim->scope->cacheKey($claim->key);

        $readFailure = null;

        try {
            $existing = $this->read($recordKey);
        } catch (IdempotencyStoreException $exception) {
            $existing = null;
            $readFailure = $exception;
        }

        if ($existing === null) {
            // The handler ran and its record is unreadable or gone (evicted, `cache:clear`): without the marker a retry runs the handler again.
            if (! $this->sealedKeys->mark($claim->scope, $claim->key)) {
                throw $readFailure ?? new IdempotencyStoreException('Failed to seal unreplayable marker.');
            }

            $this->releaseLock($recordKey, $claim->lease);

            return;
        }

        if (! is_array($existing) || ($existing['lease'] ?? null) !== $claim->lease) {
            throw new IdempotencyStoreException('Idempotency lease mismatch on seal.');
        }

        // A sealed record has no status code: claim() answers NotReplayable for it.
        try {
            $isSealed = $this->cache->put($recordKey, $this->completedRecord($existing, $claim, $now, null, null, null), $this->ttlSeconds);
        } catch (\Throwable) {
            $isSealed = false;
        }

        if (! $isSealed && ! $this->sealedKeys->mark($claim->scope, $claim->key)) {
            // Nothing durable says the handler ran; the lock is kept until lock_ttl.
            throw new IdempotencyStoreException('Failed to seal unreplayable marker.');
        }

        $this->releaseLock($recordKey, $claim->lease);
    }

    /**
     * After the handler ran and its response could not be stored, seal the key so a
     * retry cannot run the handler again, and say whether even that failed.
     *
     * @throws IdempotencyStoreException always
     */
    private function failComplete(#[\SensitiveParameter] IdempotencyClaimData $claim, DateTimeImmutable $now): never
    {
        try {
            $this->sealUnreplayable($claim, $now);
        } catch (IdempotencyStoreException $sealFailure) {
            throw new IdempotencyStoreException('Failed to persist idempotent response and to seal it unreplayable.', previous: $sealFailure);
        }

        // The backend cause can contain the replay payload as well as the lease.
        throw new IdempotencyStoreException('Failed to persist idempotent response; sealed unreplayable.');
    }

    public function abandon(#[\SensitiveParameter] IdempotencyClaimData $claim, DateTimeImmutable $now): void
    {
        if ($claim->outcome !== ClaimOutcomeEnum::New || ! $this->hasLease($claim)) {
            return;
        }

        $recordKey = $claim->scope->cacheKey($claim->key);

        try {
            $existing = $this->cache->get($recordKey);

            // Only the claim's own marker is removed: a foreign lease is a no-op.
            if (! is_array($existing) || ($existing['lease'] ?? null) !== $claim->lease) {
                return;
            }

            $this->cache->forget($recordKey);
        } catch (\Throwable) {
            // Best effort, like the database store: the caller is already failing.
        }

        $this->releaseLock($recordKey, $claim->lease);
    }

    /**
     * The stored record, or null when there is none or it is a completed record past
     * its `expires_at` (the cache TTL may not have evicted it yet), which may be
     * claimed again.
     *
     * @return array<string, mixed>|null
     */
    private function liveRecord(string $recordKey, DateTimeImmutable $now): ?array
    {
        $existing = $this->read($recordKey);

        if (! is_array($existing)) {
            return null;
        }

        /** @var array<string, mixed> $existing */
        $expiresAt = $this->intValue($existing['expires_at'] ?? null);
        $isExpiredCompletion = ($existing['status'] ?? null) === 'completed'
            && $expiresAt !== null
            && $expiresAt < $now->getTimestamp();

        return $isExpiredCompletion ? null : $existing;
    }

    /**
     * @throws IdempotencyStoreException when the cache cannot be read
     */
    private function read(string $recordKey): mixed
    {
        try {
            return $this->cache->get($recordKey);
        } catch (\Throwable) {
            throw new IdempotencyStoreException('Failed to read idempotency marker.');
        }
    }

    /**
     * Re-reads under the lock: another worker may have sealed, claimed or completed
     * the key since the first look. Null means the key may be claimed.
     */
    private function settledUnderLock(
        IdempotencyScopeData $scope,
        #[\SensitiveParameter]
        string $key,
        string $fingerprint,
        DateTimeImmutable $now,
    ): ?IdempotencyClaimData {
        $existing = $this->liveRecord($scope->cacheKey($key), $now);
        $completed = $existing === null ? null : $this->claimFromCompleted($existing, $fingerprint, $scope, $key);

        if ($completed !== null) {
            return $completed;
        }

        if ($this->sealedKeys->isMarked($scope, $key)) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
        }

        if ($existing === null) {
            return null;
        }

        // An in-progress claim younger than stale_after belongs to a live worker; one
        // without a readable start time is stale and may be taken over.
        $startedAt = $this->intValue($existing['started_at'] ?? null);

        return $startedAt !== null && $now->getTimestamp() - $startedAt < $this->staleAfterSeconds
            ? new IdempotencyClaimData(ClaimOutcomeEnum::Conflict, null, null, $scope, $key)
            : null;
    }

    /**
     * @return bool false when another worker holds the lock
     *
     * @throws IdempotencyStoreException when the lock backend fails
     */
    private function acquireLock(string $recordKey, #[\SensitiveParameter] string $owner): bool
    {
        try {
            return $this->locks->lock($recordKey.self::LOCK_SUFFIX, $this->lockTtlSeconds, $owner)->get() === true;
        } catch (\Throwable) {
            throw new IdempotencyStoreException('Failed to acquire idempotency lock.');
        }
    }

    /**
     * Best effort: an unreleased lock runs out after lock_ttl_seconds, and failing to
     * release it must not turn finished work into an error.
     */
    private function releaseLock(string $recordKey, #[\SensitiveParameter] string $owner): void
    {
        try {
            $this->locks->restoreLock($recordKey.self::LOCK_SUFFIX, $owner)->release();
        } catch (\Throwable) {
            // The lock expires on its own.
        }
    }

    /**
     * @phpstan-assert-if-true non-empty-string $claim->lease
     */
    private function hasLease(#[\SensitiveParameter] IdempotencyClaimData $claim): bool
    {
        return $claim->lease !== null && $claim->lease !== '';
    }

    /**
     * @param  array<mixed>  $existing
     * @param  array<string, string>|null  $headers
     * @return array<string, mixed>
     */
    private function completedRecord(
        #[\SensitiveParameter]
        array $existing,
        #[\SensitiveParameter]
        IdempotencyClaimData $claim,
        DateTimeImmutable $now,
        ?int $statusCode,
        #[\SensitiveParameter]
        ?array $headers,
        #[\SensitiveParameter]
        ?string $body,
    ): array {
        return [
            'v' => self::PAYLOAD_VERSION,
            'fingerprint' => $existing['fingerprint'] ?? '',
            'lease' => $claim->lease,
            'status' => 'completed',
            'status_code' => $statusCode,
            'headers' => $headers,
            'body' => $body,
            'started_at' => $this->intValue($existing['started_at'] ?? null) ?? $now->getTimestamp(),
            'expires_at' => $now->getTimestamp() + $this->ttlSeconds,
        ];
    }

    /**
     * @param  array<string, mixed>  $existing
     */
    private function claimFromCompleted(
        #[\SensitiveParameter]
        array $existing,
        string $fingerprint,
        IdempotencyScopeData $scope,
        #[\SensitiveParameter]
        string $key,
    ): ?IdempotencyClaimData {
        // A record from another payload version (a newer package, a rollback) cannot be
        // read safely, and its handler may have run: never replay it, never re-run it.
        // Records written before versioning have no `v` and are version 1.
        if (($existing['v'] ?? self::PAYLOAD_VERSION) !== self::PAYLOAD_VERSION) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
        }

        $isSameRequest = Fingerprinter::matchesStored($fingerprint, $existing['fingerprint'] ?? null);

        // A fingerprint form this release cannot compute, on a completed record or on an
        // in-progress one whose handler may have run: never replay, never take over.
        if ($isSameRequest === null) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
        }

        if (($existing['status'] ?? null) !== 'completed') {
            return null;
        }

        $statusCode = $this->intValue($existing['status_code'] ?? null);

        // A completed record without a readable status code means the handler ran but
        // its response was not stored (sealed, or corrupt): never re-execute or guess.
        if ($statusCode === null) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
        }

        if ($isSameRequest) {
            $replay = new ReplayableResponseData(
                $statusCode,
                $this->headersValue($existing['headers'] ?? null),
                $this->stringValue($existing['body'] ?? null),
            );

            return new IdempotencyClaimData(ClaimOutcomeEnum::Replay, $replay, null, $scope, $key);
        }

        return new IdempotencyClaimData(ClaimOutcomeEnum::Mismatch, null, null, $scope, $key);
    }

    /**
     * Records written by other drivers or versions may hold numeric strings.
     */
    private function intValue(mixed $value): ?int
    {
        if (is_string($value) && is_numeric($value)) {
            $value = (int) $value;
        }

        return is_int($value) ? $value : null;
    }

    private function stringValue(#[\SensitiveParameter] mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * complete() stores the sanitized `array<string, string>` headers; a list value
     * from another writer is joined, and anything else is dropped.
     *
     * @return array<string, string>
     */
    private function headersValue(#[\SensitiveParameter] mixed $headers): array
    {
        if (! is_array($headers)) {
            return [];
        }

        $normalized = [];

        foreach ($headers as $name => $value) {
            if (! is_string($name)) {
                continue;
            }

            if (is_string($value)) {
                $normalized[$name] = $value;
            } elseif (is_array($value)) {
                $normalized[$name] = implode(', ', array_map(
                    static fn (mixed $part): string => is_scalar($part) ? (string) $part : '',
                    $value,
                ));
            }
        }

        return $normalized;
    }
}
