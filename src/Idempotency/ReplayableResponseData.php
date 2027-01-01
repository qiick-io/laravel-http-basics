<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

/**
 * @api UTF-8 text/JSON response bytes safe to replay from the store.
 */
final readonly class ReplayableResponseData implements \JsonSerializable
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public int $status,
        #[\SensitiveParameter]
        public array $headers,
        #[\SensitiveParameter]
        public string $body,
    ) {}

    /** @return array{status: int} */
    public function __debugInfo(): array
    {
        return ['status' => $this->status];
    }

    /** @return array{status: int} */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /** Keep replay contents out of serialized cache or queue entries. */
    public function __serialize(): never
    {
        throw new \LogicException('Replayable responses cannot be serialized.');
    }
}
