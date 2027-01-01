<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

/**
 * @api UTF-8 text/JSON response bytes safe to replay from the store.
 *
 * @property-read array<string, string> $headers
 * @property-read string $body
 */
final readonly class ReplayableResponseData
{
    private \SensitiveParameterValue $headers;

    private \SensitiveParameterValue $body;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public int $status,
        #[\SensitiveParameter]
        array $headers,
        #[\SensitiveParameter]
        string $body,
    ) {
        $this->headers = new \SensitiveParameterValue($headers);
        $this->body = new \SensitiveParameterValue($body);
    }

    /** Only explicit reads by replay callers should expose the payload. */
    public function __get(string $name): mixed
    {
        return match ($name) {
            'headers' => $this->headers->getValue(),
            'body' => $this->body->getValue(),
            default => throw new \Error('Undefined replay response property.'),
        };
    }

    public function __isset(string $name): bool
    {
        return $name === 'headers' || $name === 'body';
    }
}
