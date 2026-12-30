<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\BackedEnumCaseNotFoundException;
use Qiick\HttpBasics\Errors\ApiRouteJson;
use Qiick\HttpBasics\Errors\ErrorCodeAugmenter;
use Qiick\HttpBasics\Errors\ExceptionErrorCodeAugmenter;
use Qiick\HttpBasics\Errors\FrameworkErrorCodeResolver;
use Qiick\HttpBasics\Errors\JsonErrorRenderer;
use Qiick\HttpBasics\Errors\ProblemDetailsErrorRenderer;
use Qiick\HttpBasics\Locale\ApiRouteClassifier;
use Symfony\Component\HttpFoundation\JsonResponse as SymfonyJsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

it('classifies no request as an API route when the pattern list is empty', function (): void {
    expect((new ApiRouteClassifier([]))->isApiRoute(Request::create('/api/items')))->toBeFalse();
});

it('adds error only on JSON responses with status at least 400', function (): void {
    $augmentor = new ErrorCodeAugmenter;

    $ok = $augmentor->augment(new JsonResponse(['message' => 'ok'], 200), 'server_error');
    expect($ok->getData(true))->toBe(['message' => 'ok']);

    $redirect = $augmentor->augment(new JsonResponse(['message' => 'go'], 399), 'http_error');
    expect($redirect->getData(true))->not->toHaveKey('error');

    $boundary = $augmentor->augment(new JsonResponse(['message' => 'bad'], 400), 'http_error');
    expect($boundary->getData(true)['error'])->toBe('http_error');

    $augmented = $augmentor->augment(new JsonResponse(['message' => 'gone'], 404), 'not_found');
    expect($augmented->getData(true))->toBe(['message' => 'gone', 'error' => 'not_found']);
});

it('leaves non-array JSON payloads untouched', function (): void {
    $augmentor = new ErrorCodeAugmenter;
    $response = new JsonResponse('plain-string-body', 500);

    expect($augmentor->augment($response, 'server_error')->getContent())->toBe('"plain-string-body"');
});

it('never overwrites an existing error member', function (): void {
    $augmentor = new ErrorCodeAugmenter;
    $response = new JsonResponse(['message' => 'no', 'error' => 'product_code'], 403);

    expect($augmentor->augment($response, 'forbidden')->getData(true)['error'])->toBe('product_code');
});

it('maps common HTTP exceptions through the framework resolver', function (): void {
    $resolver = new FrameworkErrorCodeResolver;

    expect($resolver->forException(new NotFoundHttpException))->toBe('not_found')
        ->and($resolver->forException(new TooManyRequestsHttpException))->toBe('too_many_requests')
        ->and($resolver->forException(new RuntimeException('boom')))->toBe('server_error');
});

it('augments only API route JSON through the exception callback', function (): void {
    $callback = ExceptionErrorCodeAugmenter::callback(
        new FrameworkErrorCodeResolver,
        new ApiRouteClassifier(['api/*']),
    );

    $request = Request::create('/api/widgets', 'GET');
    $response = new JsonResponse(['message' => 'missing'], 404);
    $augmented = $callback($response, new NotFoundHttpException, $request);

    expect($augmented)->toBe($response)
        ->and($augmented->getData(true)['error'])->toBe('not_found');

    $web = Request::create('/settings', 'GET');
    $untouched = $callback(new JsonResponse(['message' => 'missing'], 404), new NotFoundHttpException, $web);
    expect($untouched->getData(true))->not->toHaveKey('error');
});

it('uses a public message for framework binding 404s in either format', function (bool $shouldRenderProblem, Throwable $exception): void {
    config()->set('app.debug', false);

    $callback = ExceptionErrorCodeAugmenter::callback(
        new FrameworkErrorCodeResolver,
        new ApiRouteClassifier(['api/*']),
        $shouldRenderProblem ? new ProblemDetailsErrorRenderer(new JsonErrorRenderer) : null,
    );
    $wrappedException = new NotFoundHttpException($exception->getMessage(), $exception);
    $request = Request::create('/api/widgets/7');
    $messageKey = $shouldRenderProblem ? 'detail' : 'message';

    foreach ([$exception, $wrappedException] as $notFoundException) {
        $response = new JsonResponse(['message' => $exception->getMessage(), 'reference' => 'example'], 404);
        $response->headers->set('Content-Length', (string) strlen((string) $response->getContent()));
        $rendered = $callback($response, $notFoundException, $request);

        expect($rendered->getData(true))->toMatchArray([
            $messageKey => 'Not Found',
            'error' => 'not_found',
            'reference' => 'example',
        ])->and($rendered->headers->has('Content-Length'))->toBeFalse();
    }

    $custom = $callback(new JsonResponse(['message' => 'Widget unavailable.'], 404), $wrappedException, $request);
    expect($custom->getData(true)[$messageKey])->toBe('Widget unavailable.');
})->with(['fleet' => [false], 'problem details' => [true]])->with([
    'missing model' => [(new ModelNotFoundException)->setModel('Widget', [7])],
    'missing enum case' => [new BackedEnumCaseNotFoundException('App\\Enums\\WidgetStatus', 'missing')],
]);

it('E3 builds a machine-door JSON gate callback without an Accept header', function (): void {
    $when = ApiRouteJson::whenCallback(['api/*', 'mcp', 'mcp/*']);
    $request = Request::create('/api/items', 'GET');
    $request->headers->remove('Accept');

    expect($request->headers->has('Accept'))->toBeFalse()
        ->and($when($request))->toBeTrue()
        ->and($when(Request::create('/home', 'GET')))->toBeFalse();
});

it('keeps the Symfony JSON exception body and headers in either error format', function (bool $shouldRenderProblem): void {
    $callback = ExceptionErrorCodeAugmenter::callback(
        new FrameworkErrorCodeResolver,
        new ApiRouteClassifier(['api/*']),
        $shouldRenderProblem ? new ProblemDetailsErrorRenderer(new JsonErrorRenderer) : null,
    );
    $response = new SymfonyJsonResponse(['message' => 'Try again later.', 'reference' => 'retry-1'], 429, ['Retry-After' => '60']);
    $response->headers->set('Content-Length', (string) strlen((string) $response->getContent()));

    $augmented = $callback($response, new TooManyRequestsHttpException, Request::create('/api/widgets'));

    expect($augmented)->toBeInstanceOf(JsonResponse::class)
        ->and($augmented->getStatusCode())->toBe(429)
        ->and($augmented->headers->get('Retry-After'))->toBe('60')
        ->and($augmented->headers->has('Content-Length'))->toBeFalse()
        ->and($augmented->getData(true))->toMatchArray([
            $shouldRenderProblem ? 'detail' : 'message' => 'Try again later.',
            'reference' => 'retry-1',
            'error' => 'too_many_requests',
        ]);
})->with(['fleet' => [false], 'problem details' => [true]]);

it('falls back to a bodyless problem when the Symfony JSON exception body is unreadable', function (bool $hasContent): void {
    $callback = ExceptionErrorCodeAugmenter::callback(
        new FrameworkErrorCodeResolver,
        new ApiRouteClassifier(['api/*']),
        new ProblemDetailsErrorRenderer(new JsonErrorRenderer),
    );
    $response = $hasContent
        ? SymfonyJsonResponse::fromJsonString('{"message":', 404)
        : new class(status: 404) extends SymfonyJsonResponse
        {
            public function getContent(): string|false
            {
                return false;
            }
        };

    $augmented = $callback($response, new NotFoundHttpException, Request::create('/api/widgets'));

    expect($augmented->getData(true))->toMatchArray(['detail' => 'Not Found', 'error' => 'not_found']);
})->with(['invalid JSON' => [true], 'absent body' => [false]]);
