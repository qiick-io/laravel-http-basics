<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

/**
 * @api Outcome of a claim plus optional replay payload and opaque lease owner token.
 */
final readonly class IdempotencyClaimData implements \JsonSerializable
{
    public function __construct(
        public ClaimOutcomeEnum $outcome,
        #[\SensitiveParameter]
        public ?ReplayableResponseData $replay,
        /** Opaque owner token bound to the lock/marker; required for New claims. */
        #[\SensitiveParameter]
        public ?string $lease,
        public IdempotencyScopeData $scope,
        #[\SensitiveParameter]
        public string $key,
    ) {}

    /** @return array{outcome: ClaimOutcomeEnum, scope: IdempotencyScopeData} */
    public function __debugInfo(): array
    {
        return ['outcome' => $this->outcome, 'scope' => $this->scope];
    }

    /** @return array{outcome: ClaimOutcomeEnum, scope: IdempotencyScopeData} */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /** Keep claim keys and leases out of serialized cache or queue entries. */
    public function __serialize(): never
    {
        throw new \LogicException('Idempotency claims cannot be serialized.');
    }
}
