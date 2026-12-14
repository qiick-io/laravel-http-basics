<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

use Qiick\HttpBasics\Errors\ErrorCodeEnum;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * @api Idempotency refusal thrown by middleware; products may catch and render.
 */
final class IdempotencyRejectionException extends HttpException
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        private ErrorCodeEnum $error,
        int $statusCode,
        array $headers = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($statusCode, $error->value, $previous, $headers);
    }

    public function errorCode(): string
    {
        return $this->error->value;
    }

    public function fleetErrorCode(): ErrorCodeEnum
    {
        return $this->error;
    }
}
