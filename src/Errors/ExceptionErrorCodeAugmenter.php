<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Errors;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\BackedEnumCaseNotFoundException;
use Illuminate\Support\Facades\Config;
use JsonException;
use Qiick\HttpBasics\Contracts\ErrorCodeResolverContract;
use Qiick\HttpBasics\Locale\ApiRouteClassifier;
use Symfony\Component\HttpFoundation\JsonResponse as SymfonyJsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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

        $fleetResponse = match (true) {
            $response instanceof JsonResponse => $response,
            $response instanceof SymfonyJsonResponse => $this->decodeSymfonyJsonResponse($response),
            default => null,
        };

        if ($fleetResponse !== null) {
            $this->normalizeBindingNotFoundMessage($fleetResponse, $exception);
            $fleetResponse = $this->augmentor->augment($fleetResponse, $errorCode);

            return $this->problemDetails?->fromFleetJson($fleetResponse, $errorCode, $request) ?? $fleetResponse;
        }

        if ($this->problemDetails === null) {
            return $response;
        }

        // An unreadable or non-JSON body keeps only its status and headers.
        $bodylessResponse = new JsonResponse([], $response->getStatusCode(), $this->headersWithoutBodyFraming($response));

        return $this->problemDetails->fromFleetJson($bodylessResponse, $errorCode, $request);
    }

    /** Older Laravel versions expose model or enum details in default binding 404s. */
    private function normalizeBindingNotFoundMessage(JsonResponse $response, \Throwable $exception): void
    {
        $cause = $exception instanceof NotFoundHttpException ? $exception->getPrevious() : $exception;

        if ($response->getStatusCode() !== Response::HTTP_NOT_FOUND
            || (! $cause instanceof ModelNotFoundException && ! $cause instanceof BackedEnumCaseNotFoundException)) {
            return;
        }

        $payload = $response->getData(true);

        // A product can provide its own public message for the missing resource.
        if (! is_array($payload) || ($payload['message'] ?? null) !== $cause->getMessage()) {
            return;
        }

        $config = Config::getFacadeRoot();

        if ($config instanceof ConfigRepository && $config->get('app.debug')) {
            return;
        }

        $payload['message'] = 'Not Found';
        $response->setData($payload);
        $response->headers->remove('Content-Length');
    }

    /** Reuse the fleet JSON pipeline without carrying the original body's length. */
    private function decodeSymfonyJsonResponse(SymfonyJsonResponse $response): ?JsonResponse
    {
        try {
            $payload = json_decode((string) $response->getContent(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        $converted = new JsonResponse(status: $response->getStatusCode());
        $converted->setData($payload);
        $converted->headers = clone $response->headers;
        $converted->headers->remove('Content-Length');

        return $converted;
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
