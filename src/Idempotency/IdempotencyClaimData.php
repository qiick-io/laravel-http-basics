<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

/**
 * @api Outcome of a claim plus optional replay payload and opaque lease owner token.
 *
 * @property-read string $key
 * @property-read string|null $lease Opaque owner token bound to the lock/marker, required for New claims.
 */
final readonly class IdempotencyClaimData
{
    private \SensitiveParameterValue $key;

    private \SensitiveParameterValue $lease;

    public function __construct(
        public ClaimOutcomeEnum $outcome,
        public ?ReplayableResponseData $replay,
        #[\SensitiveParameter]
        ?string $lease,
        public IdempotencyScopeData $scope,
        #[\SensitiveParameter]
        string $key,
    ) {
        $this->key = new \SensitiveParameterValue($key);
        $this->lease = new \SensitiveParameterValue($lease);
    }

    /** Keeps direct reads available without exposing raw properties to dumpers and encoders. */
    public function __get(string $name): mixed
    {
        return match ($name) {
            'key' => $this->key->getValue(),
            'lease' => $this->lease->getValue(),
            default => throw new \Error('Undefined idempotency claim property.'),
        };
    }

    public function __isset(string $name): bool
    {
        return $name === 'key' || ($name === 'lease' && $this->lease->getValue() !== null);
    }
}
