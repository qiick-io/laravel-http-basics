<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Errors;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Qiick\HttpBasics\Contracts\ErrorCodeResolverContract;
use Qiick\HttpBasics\Locale\ApiRouteClassifier;
use Symfony\Component\HttpFoundation\Response;

/**
 * @api Builds the respond() callback that augments API route JSON ≥400 with `error`.
 *
 * With a {@see ProblemDetailsErrorRenderer} (bound from config when
 * `http-basics.errors.format=problem_details`), every API route error response
 * becomes RFC 9457 problem details, a non-JSON one (an HTML error page) included.
 * Product bootstrap:
 * `$exceptions->respond(fn ($response, $exception, $request) => app(ExceptionErrorCodeAugmenter::class)->respond($response, $exception, $request));`
 */
final class ExceptionErrorCodeAugmenter
{
    public function __construct(
        private ErrorCodeResolverContract $resolver,
        private ApiRouteClassifier $apiRoutes,
        private ErrorCodeAugmenter $augmentor = new ErrorCodeAugmenter,
        private ?ProblemDetailsErrorRenderer $problemDetails = null,
    ) {}

    public static function callback(
        ErrorCodeResolverContract $resolver,
        ApiRouteClassifier $apiRoutes,
        ?ProblemDetailsErrorRenderer $problemDetails = null,
    ): \Closure {
        return (new self($resolver, $apiRoutes, problemDetails: $problemDetails))->respond(...);
    }

    public function respond(Response $response, \Throwable $exception, Request $request): Response
    {
        if (! $this->apiRoutes->isApiRoute($request) || $response->getStatusCode() < 400) {
            return $response;
        }

        $errorCode = $this->resolver->forException($exception);

        if ($response instanceof JsonResponse) {
            $fleetResponse = $this->augmentor->augment($response, $errorCode);

            return $this->problemDetails?->fromFleetJson($fleetResponse, $errorCode, $request) ?? $fleetResponse;
        }

        if ($this->problemDetails === null) {
            return $response;
        }

        // An HTML or plain-text error page keeps only its status and headers.
        $bodylessResponse = new JsonResponse([], $response->getStatusCode(), $this->headersWithoutBodyFraming($response));

        return $this->problemDetails->fromFleetJson($bodylessResponse, $errorCode, $request);
    }

    /**
     * Symfony 8.2 types HeaderBag::all() keys as mixed; they are header names in practice.
     *
     * @return array<array-key, list<string|null>>
     */
    private function headersWithoutBodyFraming(Response $response): array
    {
        $headers = $response->headers->all();
        unset($headers['content-type'], $headers['content-length']);

        return $headers;
    }
}
