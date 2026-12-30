<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Errors;

use Illuminate\Routing\Exceptions\BackedEnumCaseNotFoundException;
use Qiick\HttpBasics\Contracts\ErrorCodeResolverContract;
use Qiick\HttpBasics\Idempotency\IdempotencyRejectionException;
use Qiick\HttpBasics\Uploads\UploadRejectedException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * @api Default register mapping from common framework exceptions to {@see ErrorCodeEnum}.
 *
 * Products may wrap or replace this resolver; it never invents product-specific codes.
 * Optional Illuminate exception classes are matched by FQCN so the package stays
 * Illuminate-http-only at runtime.
 */
final class FrameworkErrorCodeResolver implements ErrorCodeResolverContract
{
    public function forException(\Throwable $exception): string
    {
        return $this->resolve($exception)->value;
    }

    public function resolve(\Throwable $exception): ErrorCodeEnum
    {
        // A package exception already carries its precise code (idempotency_in_progress, not conflict).
        if ($exception instanceof IdempotencyRejectionException || $exception instanceof UploadRejectedException) {
            return $exception->fleetErrorCode();
        }

        if (is_a($exception, 'Illuminate\\Validation\\ValidationException')) {
            return ErrorCodeEnum::ValidationFailed;
        }

        if (is_a($exception, 'Illuminate\\Auth\\AuthenticationException')) {
            return ErrorCodeEnum::Unauthenticated;
        }

        if (is_a($exception, 'Illuminate\\Auth\\Access\\AuthorizationException')) {
            return ErrorCodeEnum::Forbidden;
        }

        if ($exception instanceof BackedEnumCaseNotFoundException || is_a($exception, 'Illuminate\\Database\\Eloquent\\ModelNotFoundException')) {
            return ErrorCodeEnum::NotFound;
        }

        if ($exception instanceof HttpExceptionInterface) {
            // Throttling (429) and MethodNotAllowedHttpException (405) are HTTP exceptions, so they land here.
            return match ($exception->getStatusCode()) {
                401 => ErrorCodeEnum::Unauthenticated,
                403 => ErrorCodeEnum::Forbidden,
                404 => ErrorCodeEnum::NotFound,
                405 => ErrorCodeEnum::MethodNotAllowed,
                409 => ErrorCodeEnum::Conflict,
                415 => ErrorCodeEnum::UnsupportedMediaType,
                422 => ErrorCodeEnum::ValidationFailed,
                429 => ErrorCodeEnum::TooManyRequests,
                503 => ErrorCodeEnum::ServiceUnavailable,
                default => $exception->getStatusCode() >= 500
                    ? ErrorCodeEnum::ServerError
                    : ErrorCodeEnum::HttpError,
            };
        }

        return ErrorCodeEnum::ServerError;
    }
}
