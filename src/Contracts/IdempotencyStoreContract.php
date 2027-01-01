<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Contracts;

use DateTimeImmutable;
use Qiick\HttpBasics\Idempotency\IdempotencyClaimData;
use Qiick\HttpBasics\Idempotency\IdempotencyContextData;
use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;
use Qiick\HttpBasics\Idempotency\IdempotencyStoreException;
use Qiick\HttpBasics\Idempotency\ReplayableResponseData;

/**
 * @api Persists idempotency markers, leases and completed replay payloads.
 */
interface IdempotencyStoreContract
{
    /**
     * Stores may record `$context` (the database store fills its audit columns);
     * it never changes the claim outcome.
     */
    public function claim(
        IdempotencyScopeData $scope,
        #[\SensitiveParameter]
        string $key,
        string $fingerprint,
        DateTimeImmutable $now,
        IdempotencyContextData $context,
    ): IdempotencyClaimData;

    /**
     * Writes the completed record only when the claim lease still matches.
     *
     * @throws IdempotencyStoreException When the lease is missing, mismatched, or
     *                                   persistence fails after the handler (fail closed:
     *                                   the marker is sealed unreplayable so retries never
     *                                   re-execute the handler).
     */
    public function complete(
        #[\SensitiveParameter]
        IdempotencyClaimData $claim,
        #[\SensitiveParameter]
        ReplayableResponseData $response,
        DateTimeImmutable $now,
    ): void;

    /**
     * Marks a New claim completed without a replay body (oversized response, handler
     * deadline exceeded, or persistence failure). Retries receive NotReplayable.
     *
     * @throws IdempotencyStoreException When the lease is missing or mismatched.
     */
    public function sealUnreplayable(#[\SensitiveParameter] IdempotencyClaimData $claim, DateTimeImmutable $now): void;

    /**
     * Drops an in-progress marker when the lease matches (handler failure / abandon).
     */
    public function abandon(#[\SensitiveParameter] IdempotencyClaimData $claim, DateTimeImmutable $now): void;
}
