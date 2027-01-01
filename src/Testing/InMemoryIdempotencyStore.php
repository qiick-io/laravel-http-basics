<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Testing;

use DateTimeImmutable;
use Qiick\HttpBasics\Contracts\IdempotencyStoreContract;
use Qiick\HttpBasics\Idempotency\ClaimOutcomeEnum;
use Qiick\HttpBasics\Idempotency\IdempotencyClaimData;
use Qiick\HttpBasics\Idempotency\IdempotencyContextData;
use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;
use Qiick\HttpBasics\Idempotency\IdempotencyStoreException;
use Qiick\HttpBasics\Idempotency\ReplayableResponseData;

/**
 * @api In-memory idempotency store for unit and kernel tests: one process, so no
 * re-read under the lock is needed, but the same outcomes, leases, lock TTL,
 * stale takeover and expiry as the real stores.
 */
final class InMemoryIdempotencyStore implements IdempotencyStoreContract
{
    /**
     * `completed` is null while the claim is in progress; a completed record without
     * a replay is sealed (the handler ran, there is nothing to replay).
     *
     * @var array<string, array{fingerprint: string, lease: \SensitiveParameterValue, startedAt: int, completed: array{replay: \SensitiveParameterValue, expiresAt: int}|null}>
     */
    private array $records = [];

    /** @var array<string, int> lock expiry per record key */
    private array $lockExpiries = [];

    public function __construct(
        private int $ttlSeconds = 86400,
        private int $lockTtlSeconds = 60,
        private int $staleAfterSeconds = 60,
    ) {}

    public function claim(
        IdempotencyScopeData $scope,
        #[\SensitiveParameter]
        string $key,
        string $fingerprint,
        DateTimeImmutable $now,
        IdempotencyContextData $context,
    ): IdempotencyClaimData {
        $recordKey = $scope->cacheKey($key);
        $record = $this->records[$recordKey] ?? null;
        $completed = $record === null ? null : $record['completed'];

        if ($record !== null && $completed !== null && $completed['expiresAt'] >= $now->getTimestamp()) {
            /** @var ?ReplayableResponseData $replay */
            $replay = $completed['replay']->getValue();

            return $this->settledClaim($record['fingerprint'], $replay, $fingerprint, $scope, $key);
        }

        $isLocked = isset($this->lockExpiries[$recordKey]) && $this->lockExpiries[$recordKey] > $now->getTimestamp();
        // An in-progress record younger than stale_after belongs to a live request.
        $isInFlight = $record !== null && $completed === null
            && $now->getTimestamp() - $record['startedAt'] < $this->staleAfterSeconds;

        if ($isLocked || $isInFlight) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::Conflict, null, null, $scope, $key);
        }

        $lease = bin2hex(random_bytes(32));
        $this->lockExpiries[$recordKey] = $now->getTimestamp() + $this->lockTtlSeconds;
        $this->records[$recordKey] = [
            'fingerprint' => $fingerprint,
            'lease' => new \SensitiveParameterValue($lease),
            'startedAt' => $now->getTimestamp(),
            'completed' => null,
        ];

        return new IdempotencyClaimData(ClaimOutcomeEnum::New, null, $lease, $scope, $key);
    }

    public function complete(
        #[\SensitiveParameter]
        IdempotencyClaimData $claim,
        #[\SensitiveParameter]
        ReplayableResponseData $response,
        DateTimeImmutable $now,
    ): void {
        $this->finish($claim, $now, 'Cannot complete a claim that is not new.', 'Idempotency lease mismatch on complete.', $response);
    }

    public function sealUnreplayable(#[\SensitiveParameter] IdempotencyClaimData $claim, DateTimeImmutable $now): void
    {
        $this->finish($claim, $now, 'Cannot seal a claim that is not new.', 'Idempotency lease mismatch on seal.', null);
    }

    public function abandon(#[\SensitiveParameter] IdempotencyClaimData $claim, DateTimeImmutable $now): void
    {
        $recordKey = $claim->scope->cacheKey($claim->key);

        // Only a new claim's own marker and lock are removed: anything else is a no-op.
        if ($claim->outcome === ClaimOutcomeEnum::New && ($this->records[$recordKey]['lease'] ?? null)?->getValue() === $claim->lease) {
            unset($this->records[$recordKey], $this->lockExpiries[$recordKey]);
        }
    }

    /**
     * Completes the record (sealed when `$replay` is null) under the claim's own
     * lease, then frees its lock.
     *
     * @throws IdempotencyStoreException when the claim is not new or does not own the record
     */
    private function finish(
        #[\SensitiveParameter]
        IdempotencyClaimData $claim,
        DateTimeImmutable $now,
        string $notNewMessage,
        string $mismatchMessage,
        #[\SensitiveParameter]
        ?ReplayableResponseData $replay,
    ): void {
        if ($claim->outcome !== ClaimOutcomeEnum::New) {
            throw new IdempotencyStoreException($notNewMessage);
        }

        $recordKey = $claim->scope->cacheKey($claim->key);
        $record = $this->records[$recordKey] ?? null;

        // A missing or empty lease never matches the 64-character lease of a record.
        if ($record === null || $record['lease']->getValue() !== $claim->lease) {
            throw new IdempotencyStoreException($mismatchMessage);
        }

        $record['completed'] = ['replay' => new \SensitiveParameterValue($replay), 'expiresAt' => $now->getTimestamp() + $this->ttlSeconds];
        $this->records[$recordKey] = $record;
        unset($this->lockExpiries[$recordKey]);
    }

    /**
     * The answer a live completed record gives: NotReplayable when sealed, otherwise
     * a replay for the same fingerprint and a mismatch for any other.
     */
    private function settledClaim(
        string $storedFingerprint,
        #[\SensitiveParameter]
        ?ReplayableResponseData $replay,
        string $fingerprint,
        IdempotencyScopeData $scope,
        #[\SensitiveParameter]
        string $key,
    ): IdempotencyClaimData {
        if ($replay === null) {
            return new IdempotencyClaimData(ClaimOutcomeEnum::NotReplayable, null, null, $scope, $key);
        }

        return $storedFingerprint === $fingerprint
            ? new IdempotencyClaimData(ClaimOutcomeEnum::Replay, $replay, null, $scope, $key)
            : new IdempotencyClaimData(ClaimOutcomeEnum::Mismatch, null, null, $scope, $key);
    }
}
