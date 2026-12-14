<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Qiick\HttpBasics\Contracts\CredentialBucketResolverContract;
use Qiick\HttpBasics\Contracts\IdempotencyErrorRendererContract;
use Qiick\HttpBasics\Contracts\IdempotencyStoreContract;
use Qiick\HttpBasics\Errors\ErrorCodeEnum;
use Qiick\HttpBasics\Errors\JsonErrorRenderer;
use Qiick\HttpBasics\Idempotency\AnonymousBucketResolver;
use Qiick\HttpBasics\Idempotency\CacheIdempotencyStore;
use Qiick\HttpBasics\Idempotency\ClaimOutcomeEnum;
use Qiick\HttpBasics\Idempotency\Fingerprinter;
use Qiick\HttpBasics\Idempotency\HandleIdempotencyMiddleware;
use Qiick\HttpBasics\Idempotency\IdempotencyClaimData;
use Qiick\HttpBasics\Idempotency\IdempotencyContextData;
use Qiick\HttpBasics\Idempotency\IdempotencyKeyFormatEnum;
use Qiick\HttpBasics\Idempotency\IdempotencyKeyValidator;
use Qiick\HttpBasics\Idempotency\IdempotencyRejectionException;
use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;
use Qiick\HttpBasics\Idempotency\IdempotencyStoreException;
use Qiick\HttpBasics\Idempotency\NullCredentialBucketResolver;
use Qiick\HttpBasics\Idempotency\ReplayableResponseData;
use Qiick\HttpBasics\Idempotency\ReplayHeaderSanitizer;
use Qiick\HttpBasics\Locale\ApiRouteClassifier;
use Qiick\HttpBasics\Locale\ConfigDefaultLocaleResolver;
use Qiick\HttpBasics\Locale\ConfigSupportedLocales;
use Qiick\HttpBasics\Locale\LocaleNegotiator;
use Qiick\HttpBasics\Locale\LocaleResolutionData;
use Qiick\HttpBasics\Locale\LocaleSourceEnum;
use Qiick\HttpBasics\RequestId\RequestIdData;
use Qiick\HttpBasics\RequestId\RequestIdResolver;
use Qiick\HttpBasics\RequestId\RequestIdSourceEnum;
use Qiick\HttpBasics\Testing\FakeCredentialBucketResolver;
use Qiick\HttpBasics\Testing\InMemoryIdempotencyStore;
use Qiick\HttpBasics\Tests\Support\FakeHighResolutionClock;
use Qiick\HttpBasics\Tests\Support\FaultyCacheRepository;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->store = new InMemoryIdempotencyStore;
    $this->app->forgetInstance(IdempotencyStoreContract::class);
    $this->app->instance(IdempotencyStoreContract::class, $this->store);
    $this->app->instance(CredentialBucketResolverContract::class, new FakeCredentialBucketResolver('tenant:1'));
});

function idempotencyRequest(string $body = '{"name":"a"}', string $method = 'POST'): Request
{
    return Request::create(
        '/api/widgets',
        $method,
        [],
        [],
        [],
        [
            'HTTP_Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440010',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ],
        $body,
    );
}

/**
 * @param  list<string>  $methods
 */
function makeIdempotencyMiddleware(
    IdempotencyStoreContract $store,
    CredentialBucketResolverContract $credentials,
    bool $isAnonymousEnabled = false,
    array $methods = ['POST', 'PATCH'],
    bool $shouldRequireJson = true,
    int $staleAfterSeconds = 60,
    int $maxBodyBytes = 1048576,
    ?ReplayHeaderSanitizer $headerSanitizer = null,
    ?IdempotencyErrorRendererContract $errorRenderer = null,
    int $maxResponseBytes = 1048576,
    ?string $replayHeaderName = HandleIdempotencyMiddleware::DEFAULT_REPLAY_HEADER,
): HandleIdempotencyMiddleware {
    return new HandleIdempotencyMiddleware(
        $store,
        new Fingerprinter,
        new IdempotencyKeyValidator(IdempotencyKeyFormatEnum::Uuid),
        $credentials,
        new AnonymousBucketResolver(str_repeat('s', 32), ['ip', 'route']),
        $isAnonymousEnabled,
        $errorRenderer ?? new JsonErrorRenderer,
        $headerSanitizer ?? new ReplayHeaderSanitizer(['Content-Type'], ['Set-Cookie']),
        app(RequestIdResolver::class),
        $doors = new ApiRouteClassifier(['api/*']),
        new LocaleNegotiator(
            new ConfigSupportedLocales(['en', 'it']),
            new ConfigDefaultLocaleResolver('en'),
            $doors,
        ),
        $methods,
        $shouldRequireJson,
        $maxBodyBytes,
        $maxResponseBytes,
        60,
        min(55, $staleAfterSeconds),
        $staleAfterSeconds,
        $replayHeaderName,
    );
}

it('rejects malformed keys before touching the store', function (): void {
    $request = idempotencyRequest();
    $request->headers->set('Idempotency-Key', 'not-valid');

    $middleware = app(HandleIdempotencyMiddleware::class);
    $response = $middleware->handle($request, static fn () => response()->noContent());

    expect($response->getStatusCode())->toBe(400);
});

it('passes through optional routes without a key', function (): void {
    $request = Request::create(
        '/api/widgets',
        'POST',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        '{}',
    );

    $middleware = app(HandleIdempotencyMiddleware::class);
    $response = $middleware->handle($request, static fn () => response()->json(['ok' => true]), 'optional');

    expect($response->getStatusCode())->toBe(200);
});

it('seals streamed responses without storing the stream', function (): void {
    $middleware = app(HandleIdempotencyMiddleware::class);
    $request = idempotencyRequest();

    $middleware->handle($request, static fn () => new StreamedResponse(function (): void {
        echo 'stream';
    }));

    $scope = new IdempotencyScopeData(
        'tenant:1',
        'POST',
        '/api/widgets',
    );
    $again = $this->store->claim(
        $scope,
        '550e8400-e29b-41d4-a716-446655440010',
        app(Fingerprinter::class)->fingerprint($request, 1048576),
        new DateTimeImmutable,
        idempotencyContext(),
    );

    expect($again->outcome)->toBe(ClaimOutcomeEnum::NotReplayable);
});

it('rethrows exceptions after abandoning the in-flight claim', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $request = idempotencyRequest();
    $request->headers->set('Idempotency-Key', '550e8400-e29b-41d4-a716-446655440099');

    expect(fn () => $middleware->handle($request, static function (): void {
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class);

    $again = $this->store->claim(
        new IdempotencyScopeData('tenant:1', 'POST', '/api/widgets'),
        '550e8400-e29b-41d4-a716-446655440099',
        'fp',
        new DateTimeImmutable,
        idempotencyContext(),
    );
    expect($again->outcome)->toBe(ClaimOutcomeEnum::New);
});

it('passes non-idempotent methods straight through', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $request = Request::create('/api/widgets', 'GET');

    $response = $middleware->handle($request, static fn () => response('ok', 200));

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getContent())->toBe('ok');
});

it('distinguishes missing and invalid keys on non-replayable required routes', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));

    $missing = Request::create('/api/widgets', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
    $missingResponse = $middleware->handle($missing, static fn () => response('x'), 'replayable=false');
    expect($missingResponse->getStatusCode())->toBe(400)
        ->and($missingResponse->getData(true)['error'])->toBe('idempotency_key_required');

    $invalid = idempotencyRequest();
    $invalid->headers->set('Idempotency-Key', 'bad');
    $invalidResponse = $middleware->handle($invalid, static fn () => response('x'), 'replayable=false');
    expect($invalidResponse->getStatusCode())->toBe(400)
        ->and($invalidResponse->getData(true)['error'])->toBe('idempotency_key_invalid');
});

it('requires a key when the route says required', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $request = Request::create('/api/widgets', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');

    $response = $middleware->handle($request, static fn () => response('x'), 'required');

    expect($response->getStatusCode())->toBe(400)
        ->and($response->getData(true)['error'])->toBe('idempotency_key_required');
});

it('treats replayable=FALSE as disabled case-insensitively', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $request = idempotencyRequest();

    $response = $middleware->handle($request, static fn () => response('once', 201), 'replayable=FALSE');

    expect($response->getContent())->toBe('once');
    $again = $middleware->handle($request, static fn () => response('twice', 201), 'replayable=FALSE');
    expect($again->getStatusCode())->toBe(409)
        ->and($again->getData(true)['error'])->toBe('idempotency_not_replayable');
});

it('clamps max handler seconds to at least one and uses the store lock for Conflict Retry-After', function (): void {
    $store = new class implements IdempotencyStoreContract
    {
        public function claim(IdempotencyScopeData $scope, string $key, string $fingerprint, DateTimeImmutable $now, IdempotencyContextData $context): IdempotencyClaimData
        {
            return new IdempotencyClaimData(ClaimOutcomeEnum::Conflict, null, null, $scope, $key);
        }

        public function complete(IdempotencyClaimData $claim, ReplayableResponseData $response, DateTimeImmutable $now): void {}

        public function sealUnreplayable(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}

        public function abandon(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}
    };

    $middleware = makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'));
    $response = $middleware->handle(
        idempotencyRequest(),
        static fn () => response('x'),
        'max_handler_seconds=-5',
    );

    expect($response->getStatusCode())->toBe(409)
        ->and($response->headers->get('Retry-After'))->toBe('60');
});

it('rejects the lock_ttl_seconds middleware option', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));

    expect(fn () => $middleware->handle(
        idempotencyRequest(),
        static fn () => response('x'),
        'lock_ttl_seconds=9',
    ))->toThrow(InvalidArgumentException::class);
});

it('rejects max_handler_seconds that meet or exceed the store lock TTL before running the handler', function (): void {
    $runs = 0;
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));

    expect(fn () => $middleware->handle(
        idempotencyRequest(),
        static function () use (&$runs) {
            $runs++;

            return response('x');
        },
        'max_handler_seconds=60',
    ))->toThrow(InvalidArgumentException::class);

    expect($runs)->toBe(0);

    expect(fn () => $middleware->handle(
        idempotencyRequest(),
        static function () use (&$runs) {
            $runs++;

            return response('x');
        },
        'max_handler_seconds=120',
    ))->toThrow(InvalidArgumentException::class);

    expect($runs)->toBe(0);
});

it('seals redirects and respects the status boundaries for replay', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $keyBase = '550e8400-e29b-41d4-a716-4466554401';

    foreach ([199 => '20', 200 => '21', 299 => '22', 300 => '23', 399 => '24', 400 => '25', 499 => '26'] as $status => $suffix) {
        $request = idempotencyRequest();
        $request->headers->set('Idempotency-Key', $keyBase.$suffix);
        $middleware->handle($request, static fn () => response('body', $status));
    }

    foreach (['20' => ClaimOutcomeEnum::New, '23' => ClaimOutcomeEnum::NotReplayable, '24' => ClaimOutcomeEnum::NotReplayable] as $suffix => $outcome) {
        $again = $this->store->claim(
            new IdempotencyScopeData('tenant:1', 'POST', '/api/widgets'),
            $keyBase.$suffix,
            'fp',
            new DateTimeImmutable,
            idempotencyContext(),
        );
        expect($again->outcome)->toBe($outcome);
    }

    foreach (['21', '22', '25', '26'] as $suffix) {
        $again = $this->store->claim(
            new IdempotencyScopeData('tenant:1', 'POST', '/api/widgets'),
            $keyBase.$suffix,
            'fp',
            new DateTimeImmutable,
            idempotencyContext(),
        );
        expect($again->outcome)->toBe(ClaimOutcomeEnum::Mismatch);
    }
});

it('completes empty utf-8 bodies', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));

    $empty = idempotencyRequest();
    $empty->headers->set('Idempotency-Key', '550e8400-e29b-41d4-a716-446655440130');
    $middleware->handle($empty, static fn () => response('', 204));

    $second = $middleware->handle($empty, static fn () => response('fresh', 200));
    expect($second->getStatusCode())->toBe(204)
        ->and($second->getContent())->toBe('');
});

it('rejects missing keys on required non-replayable routes and passes valid keys through', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));

    $missing = Request::create('/api/widgets', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
    expect($middleware->handle($missing, static fn () => response('x'), 'replayable=false')->getStatusCode())->toBe(400);

    $invalid = idempotencyRequest();
    $invalid->headers->set('Idempotency-Key', 'bad');
    expect($middleware->handle($invalid, static fn () => response('x'), 'replayable=false')->getStatusCode())->toBe(400);

    $valid = idempotencyRequest();
    expect($middleware->handle($valid, static fn () => response('once', 201), 'required', 'replayable=false')->getContent())->toBe('once');
});

it('uses the store lock TTL for Conflict Retry-After regardless of max_handler_seconds', function (): void {
    $store = new class implements IdempotencyStoreContract
    {
        public function claim(IdempotencyScopeData $scope, string $key, string $fingerprint, DateTimeImmutable $now, IdempotencyContextData $context): IdempotencyClaimData
        {
            return new IdempotencyClaimData(ClaimOutcomeEnum::Conflict, null, null, $scope, $key);
        }

        public function complete(IdempotencyClaimData $claim, ReplayableResponseData $response, DateTimeImmutable $now): void {}

        public function sealUnreplayable(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}

        public function abandon(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}
    };

    $middleware = makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'));
    $response = $middleware->handle(
        idempotencyRequest(),
        static fn () => response('nope'),
        'max_handler_seconds=3',
        'required',
    );

    expect($response->getStatusCode())->toBe(409)
        ->and($response->headers->get('Retry-After'))->toBe('60');
});

it('rejects when credentials and anonymous buckets are unavailable', function (): void {
    $middleware = makeIdempotencyMiddleware(
        $this->store,
        new NullCredentialBucketResolver,
        isAnonymousEnabled: false,
        staleAfterSeconds: 17,
    );

    $response = $middleware->handle(idempotencyRequest(), static fn () => response('x'));

    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('17');
});

it('falls back to the anonymous bucket when credentials are empty', function (): void {
    $middleware = makeIdempotencyMiddleware(
        $this->store,
        new FakeCredentialBucketResolver(''),
        isAnonymousEnabled: true,
    );

    $response = $middleware->handle(
        idempotencyRequest(),
        static fn () => response()->json(['ok' => true], 201),
    );

    expect($response->getStatusCode())->toBe(201);
});

it('maps store claim failures to unavailable', function (): void {
    $store = new class implements IdempotencyStoreContract
    {
        public function claim(IdempotencyScopeData $scope, string $key, string $fingerprint, DateTimeImmutable $now, IdempotencyContextData $context): IdempotencyClaimData
        {
            throw new IdempotencyStoreException('down');
        }

        public function complete(IdempotencyClaimData $claim, ReplayableResponseData $response, DateTimeImmutable $now): void {}

        public function sealUnreplayable(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}

        public function abandon(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}
    };

    $middleware = makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'), staleAfterSeconds: 12);
    $response = $middleware->handle(idempotencyRequest(), static fn () => response('x'));

    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('12');
});

it('replays completed claims and overlays the current request id', function (): void {
    $store = new class implements IdempotencyStoreContract
    {
        public function claim(IdempotencyScopeData $scope, string $key, string $fingerprint, DateTimeImmutable $now, IdempotencyContextData $context): IdempotencyClaimData
        {
            return new IdempotencyClaimData(
                ClaimOutcomeEnum::Replay,
                new ReplayableResponseData(200, ['Content-Type' => 'application/json'], '{"cached":true}'),
                null,
                $scope,
                $key,
            );
        }

        public function complete(IdempotencyClaimData $claim, ReplayableResponseData $response, DateTimeImmutable $now): void {}

        public function sealUnreplayable(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}

        public function abandon(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}
    };

    Context::add(RequestIdResolver::VISIBLE_CONTEXT_KEY, '11111111-1111-4111-8111-111111111111');
    Context::addHidden('http_basics.request_id_source', RequestIdSourceEnum::Generated->value);

    $middleware = makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'));
    $response = $middleware->handle(idempotencyRequest(), static fn () => response('fresh'));

    expect($response->getContent())->toBe('{"cached":true}')
        ->and($response->headers->get(RequestIdData::HEADER))->toBe('11111111-1111-4111-8111-111111111111');
});

it('treats a null replay payload as unavailable', function (): void {
    $store = new class implements IdempotencyStoreContract
    {
        public function claim(IdempotencyScopeData $scope, string $key, string $fingerprint, DateTimeImmutable $now, IdempotencyContextData $context): IdempotencyClaimData
        {
            return new IdempotencyClaimData(ClaimOutcomeEnum::Replay, null, null, $scope, $key);
        }

        public function complete(IdempotencyClaimData $claim, ReplayableResponseData $response, DateTimeImmutable $now): void {}

        public function sealUnreplayable(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}

        public function abandon(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}
    };

    $middleware = makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'), staleAfterSeconds: 4);
    $response = $middleware->handle(idempotencyRequest(), static fn () => response('x'));

    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('4');
});

it('maps mismatch claims to payload mismatch', function (): void {
    $store = new class implements IdempotencyStoreContract
    {
        public function claim(IdempotencyScopeData $scope, string $key, string $fingerprint, DateTimeImmutable $now, IdempotencyContextData $context): IdempotencyClaimData
        {
            return new IdempotencyClaimData(ClaimOutcomeEnum::Mismatch, null, null, $scope, $key);
        }

        public function complete(IdempotencyClaimData $claim, ReplayableResponseData $response, DateTimeImmutable $now): void {}

        public function sealUnreplayable(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}

        public function abandon(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}
    };

    $middleware = makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'));
    expect($middleware->handle(idempotencyRequest(), static fn () => response('x'))->getStatusCode())->toBe(422);
});

it('turns oversized payloads into http 413', function (): void {
    $middleware = makeIdempotencyMiddleware(
        $this->store,
        new FakeCredentialBucketResolver('tenant:1'),
        maxBodyBytes: 8,
    );

    try {
        $middleware->handle(idempotencyRequest('{"name":"too-large"}'), static fn () => response('x'));
        expect(false)->toBeTrue();
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(413);
    }
});

it('returns 422 when the fingerprinter rejects json', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $response = $middleware->handle(idempotencyRequest('{not-json'), static fn () => response('x'));

    expect($response->getStatusCode())->toBe(422)
        ->and($response->getData(true)['error'])->toBe('validation_failed');
});

it('seals binary, non-UTF-8, redirect and denied-header responses and abandons 429', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $keyBase = '550e8400-e29b-41d4-a716-4466554400';

    $tmp = tempnam(sys_get_temp_dir(), 'idem');
    expect($tmp)->not->toBeFalse();
    file_put_contents((string) $tmp, 'bin');

    $binaryRequest = idempotencyRequest();
    $binaryRequest->headers->set('Idempotency-Key', $keyBase.'11');
    $middleware->handle($binaryRequest, static fn () => new BinaryFileResponse((string) $tmp));

    $utfRequest = idempotencyRequest();
    $utfRequest->headers->set('Idempotency-Key', $keyBase.'12');
    $middleware->handle($utfRequest, static fn () => response("\xFF\xFE", 200));

    $rateRequest = idempotencyRequest();
    $rateRequest->headers->set('Idempotency-Key', $keyBase.'13');
    $middleware->handle($rateRequest, static fn () => response('slow', 429));

    $redirectRequest = idempotencyRequest();
    $redirectRequest->headers->set('Idempotency-Key', $keyBase.'14');
    $middleware->handle($redirectRequest, static fn () => response('go', 302));

    $deniedRequest = idempotencyRequest();
    $deniedRequest->headers->set('Idempotency-Key', $keyBase.'15');
    $middleware->handle($deniedRequest, static function () {
        $response = response('cookie', 200);
        $response->headers->set('Set-Cookie', 'a=b');

        return $response;
    });

    foreach (['11', '12', '13', '14', '15'] as $suffix) {
        $again = $this->store->claim(
            new IdempotencyScopeData('tenant:1', 'POST', '/api/widgets'),
            $keyBase.$suffix,
            'fp',
            new DateTimeImmutable,
            idempotencyContext(),
        );
        expect($again->outcome)->toBe($suffix === '13' ? ClaimOutcomeEnum::New : ClaimOutcomeEnum::NotReplayable);
    }

    @unlink((string) $tmp);
});

it('maps complete failures to unavailable after the handler succeeds', function (): void {
    $store = new class implements IdempotencyStoreContract
    {
        public function claim(IdempotencyScopeData $scope, string $key, string $fingerprint, DateTimeImmutable $now, IdempotencyContextData $context): IdempotencyClaimData
        {
            return new IdempotencyClaimData(ClaimOutcomeEnum::New, null, str_repeat('a', 64), $scope, $key);
        }

        public function complete(IdempotencyClaimData $claim, ReplayableResponseData $response, DateTimeImmutable $now): void
        {
            throw new IdempotencyStoreException('cannot complete');
        }

        public function sealUnreplayable(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}

        public function abandon(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}
    };

    $middleware = makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'), staleAfterSeconds: 8);
    $response = $middleware->handle(idempotencyRequest(), static fn () => response('ok', 200));

    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('8');
});

it('rejects blank and whitespace-only idempotency keys', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $request = idempotencyRequest();
    $request->headers->set('Idempotency-Key', '   ');

    expect($middleware->handle($request, static fn () => response('x'))->getStatusCode())->toBe(400);
});

it('trims idempotency keys before validation', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $request = idempotencyRequest();
    $request->headers->set('Idempotency-Key', '  550e8400-e29b-41d4-a716-446655440010  ');

    $response = $middleware->handle($request, static fn () => response('ok', 200));

    expect($response->getContent())->toBe('ok');
});

it('allows non-json content type when require_json is off', function (): void {
    $middleware = makeIdempotencyMiddleware(
        $this->store,
        new FakeCredentialBucketResolver('tenant:1'),
        shouldRequireJson: false,
    );
    $request = Request::create(
        '/api/widgets',
        'POST',
        [],
        [],
        [],
        [
            'HTTP_Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440016',
            'CONTENT_TYPE' => 'text/plain',
        ],
        '{}',
    );

    expect($middleware->handle($request, static fn () => response('ok', 200))->getContent())->toBe('ok');
});

it('rejects non-response return values from $next', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));

    expect(fn () => $middleware->handle(idempotencyRequest(), static fn () => 'string'))
        ->toThrow(UnexpectedValueException::class);
});

it('includes accept-language in the fingerprint for API routes', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));

    $withLanguage = idempotencyRequest();
    $withLanguage->headers->set('Accept-Language', 'it');
    $withLanguage->headers->set('Idempotency-Key', '550e8400-e29b-41d4-a716-446655440017');
    $middleware->handle($withLanguage, static fn () => response('first', 200));

    $withoutLanguage = idempotencyRequest();
    $withoutLanguage->headers->set('Idempotency-Key', '550e8400-e29b-41d4-a716-446655440017');
    $second = $middleware->handle($withoutLanguage, static fn () => response('second', 200));

    expect($second->getStatusCode())->toBe(422);
});

it('returns 409 not_replayable for sealed completed-without-body claims', function (): void {
    $store = new InMemoryIdempotencyStore;
    $scope = new IdempotencyScopeData('tenant:1', 'POST', '/api/widgets');
    $now = new DateTimeImmutable;
    $key = '550e8400-e29b-41d4-a716-446655440090';
    $claim = $store->claim($scope, $key, app(Fingerprinter::class)->fingerprint(idempotencyRequest(), 1048576), $now, idempotencyContext());
    $store->sealUnreplayable($claim, $now);

    $this->app->instance(IdempotencyStoreContract::class, $store);
    $middleware = makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'));
    $request = idempotencyRequest();
    $request->headers->set('Idempotency-Key', $key);

    $response = $middleware->handle($request, static function (): never {
        throw new RuntimeException('handler must not run');
    });

    expect($response->getStatusCode())->toBe(409)
        ->and($response->getData(true)['error'])->toBe(ErrorCodeEnum::IdempotencyNotReplayable->value);
});

it('seals unreplayable when the response exceeds max_response_bytes', function (): void {
    $middleware = makeIdempotencyMiddleware(
        $this->store,
        new FakeCredentialBucketResolver('tenant:1'),
        maxBodyBytes: 1048576,
    );

    // Rebuild with tiny max_response_bytes
    $middleware = new HandleIdempotencyMiddleware(
        $this->store,
        new Fingerprinter,
        new IdempotencyKeyValidator(IdempotencyKeyFormatEnum::Uuid),
        new FakeCredentialBucketResolver('tenant:1'),
        new AnonymousBucketResolver(str_repeat('s', 32), ['ip', 'route']),
        false,
        new JsonErrorRenderer,
        new ReplayHeaderSanitizer(['Content-Type'], ['Set-Cookie']),
        app(RequestIdResolver::class),
        $doors = new ApiRouteClassifier(['api/*']),
        new LocaleNegotiator(
            new ConfigSupportedLocales(['en', 'it']),
            new ConfigDefaultLocaleResolver('en'),
            $doors,
        ),
        ['POST', 'PATCH'],
        true,
        1048576,
        16,
        60,
        55,
        60,
    );

    $key = '550e8400-e29b-41d4-a716-446655440091';
    $request = idempotencyRequest();
    $request->headers->set('Idempotency-Key', $key);
    $runs = 0;

    $first = $middleware->handle($request, static function () use (&$runs) {
        $runs++;

        return response(str_repeat('y', 64), 201);
    });

    expect($first->getStatusCode())->toBe(201)
        ->and($first->getContent())->toBe(str_repeat('y', 64))
        ->and($runs)->toBe(1);

    $second = $middleware->handle($request, static function () use (&$runs) {
        $runs++;

        return response('nope', 201);
    });

    expect($second->getStatusCode())->toBe(409)
        ->and($second->getData(true)['error'])->toBe(ErrorCodeEnum::IdempotencyNotReplayable->value)
        ->and($runs)->toBe(1);
});

it('sets Idempotent-Replayed on cache replays', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $key = '550e8400-e29b-41d4-a716-446655440093';
    $request = idempotencyRequest();
    $request->headers->set('Idempotency-Key', $key);

    $first = $middleware->handle($request, static fn () => response('ok', 201, ['Content-Type' => 'text/plain']));
    $second = $middleware->handle($request, static fn () => response('nope', 201));

    expect($first->headers->get('Idempotent-Replayed'))->toBeNull()
        ->and($second->getStatusCode())->toBe(201)
        ->and($second->getContent())->toBe('ok')
        ->and($second->headers->get('Idempotent-Replayed'))->toBe('true');
});

it('enforces max_handler_seconds and seals unreplayable after a slow handler', function (): void {
    $middleware = new HandleIdempotencyMiddleware(
        $this->store,
        new Fingerprinter,
        new IdempotencyKeyValidator(IdempotencyKeyFormatEnum::Uuid),
        new FakeCredentialBucketResolver('tenant:1'),
        new AnonymousBucketResolver(str_repeat('s', 32), ['ip', 'route']),
        false,
        new JsonErrorRenderer,
        new ReplayHeaderSanitizer(['Content-Type'], ['Set-Cookie']),
        app(RequestIdResolver::class),
        $doors = new ApiRouteClassifier(['api/*']),
        new LocaleNegotiator(
            new ConfigSupportedLocales(['en', 'it']),
            new ConfigDefaultLocaleResolver('en'),
            $doors,
        ),
        ['POST', 'PATCH'],
        true,
        1048576,
        1048576,
        60,
        55,
        60,
    );

    $key = '550e8400-e29b-41d4-a716-446655440092';
    $request = idempotencyRequest();
    $request->headers->set('Idempotency-Key', $key);
    $runs = 0;

    $first = $middleware->handle($request, static function () use (&$runs) {
        $runs++;
        usleep(1_200_000);

        return response('ok', 201);
    }, 'max_handler_seconds=1');

    expect($first->getStatusCode())->toBe(503)->and($runs)->toBe(1);

    $second = $middleware->handle($request, static function () use (&$runs) {
        $runs++;

        return response('again', 201);
    }, 'max_handler_seconds=1');

    // Sealed, not merely still locked: the retry is told the response is gone for good.
    expect($second->getStatusCode())->toBe(409)
        ->and($second->getData(true)['error'] ?? null)->toBe(ErrorCodeEnum::IdempotencyNotReplayable->value)
        ->and($runs)->toBe(1);
});

it('accepts application/json content type case-insensitively with parameters', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $request = Request::create(
        '/api/widgets',
        'POST',
        [],
        [],
        [],
        [
            'HTTP_Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440093',
            'CONTENT_TYPE' => 'Application/JSON; charset=utf-8',
        ],
        '{}',
    );

    expect($middleware->handle($request, static fn () => response('ok', 200))->getContent())->toBe('ok');
});

it('accepts application/merge-patch+json and other application/*+json types', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));

    $mergePatch = Request::create(
        '/api/widgets',
        'PATCH',
        [],
        [],
        [],
        [
            'HTTP_Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440094',
            'CONTENT_TYPE' => 'application/merge-patch+json',
        ],
        '{"name":"patched"}',
    );

    expect($middleware->handle($mergePatch, static fn () => response('patched', 200))->getContent())->toBe('patched');

    $problemJson = Request::create(
        '/api/widgets',
        'POST',
        [],
        [],
        [],
        [
            'HTTP_Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440095',
            'CONTENT_TYPE' => 'application/vnd.api+json',
        ],
        '{}',
    );

    expect($middleware->handle($problemJson, static fn () => response('ok', 200))->getContent())->toBe('ok');

    $notStructuredSuffix = Request::create(
        '/api/widgets',
        'POST',
        [],
        [],
        [],
        [
            'HTTP_Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440096',
            'CONTENT_TYPE' => 'application/jsonx',
        ],
        '{}',
    );

    expect($middleware->handle($notStructuredSuffix, static fn () => response('x', 200))->getStatusCode())->toBe(415);
});

it('falls through empty credential buckets to anonymous when enabled', function (): void {
    $middleware = makeIdempotencyMiddleware(
        $this->store,
        new FakeCredentialBucketResolver(''),
        isAnonymousEnabled: true,
    );

    $response = $middleware->handle(idempotencyRequest(), static fn () => response('anon', 201));

    expect($response->getContent())->toBe('anon');
});

it('maps claim QueryException-equivalent store failures to 503 with Retry-After', function (): void {
    $store = new class implements IdempotencyStoreContract
    {
        public function claim(IdempotencyScopeData $scope, string $key, string $fingerprint, DateTimeImmutable $now, IdempotencyContextData $context): IdempotencyClaimData
        {
            throw new IdempotencyStoreException('Failed to read idempotency marker.');
        }

        public function complete(IdempotencyClaimData $claim, ReplayableResponseData $response, DateTimeImmutable $now): void {}

        public function sealUnreplayable(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}

        public function abandon(IdempotencyClaimData $claim, DateTimeImmutable $now): void {}
    };

    $middleware = makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'), staleAfterSeconds: 9);
    $response = $middleware->handle(idempotencyRequest(), static fn () => response('x'));

    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('9')
        ->and($response->getData(true)['error'])->toBe(ErrorCodeEnum::IdempotencyUnavailable->value);
});

it('renders malformed JSON through IdempotencyErrorRendererContract as validation_failed', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $response = $middleware->handle(idempotencyRequest('{not-json'), static fn () => response('x'));

    expect($response->getStatusCode())->toBe(422)
        ->and($response->getData(true)['error'])->toBe('validation_failed')
        ->and($response->getData(true)['message'])->toBe('The given data was invalid.');
});

/**
 * Error renderer that keeps every rejection so tests can inspect its exact headers.
 */
function capturingErrorRenderer(): IdempotencyErrorRendererContract
{
    return new class implements IdempotencyErrorRendererContract
    {
        /** @var list<IdempotencyRejectionException> */
        public array $rejections = [];

        public function render(IdempotencyRejectionException $rejection, Request $request): JsonResponse
        {
            $this->rejections[] = $rejection;

            return (new JsonErrorRenderer)->render($rejection, $request);
        }
    };
}

it('hands the renderer Retry-After values as strings', function (): void {
    $renderer = capturingErrorRenderer();
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'), errorRenderer: $renderer);
    $unbucketed = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver(null), errorRenderer: $renderer, staleAfterSeconds: 7);

    $this->store->claim(
        new IdempotencyScopeData('tenant:1', 'POST', '/api/widgets'),
        '550e8400-e29b-41d4-a716-446655440010',
        'held',
        new DateTimeImmutable,
        idempotencyContext(),
    );
    $middleware->handle(idempotencyRequest(), static fn () => response('x'));
    $unbucketed->handle(idempotencyRequest(), static fn () => response('x'));

    expect($renderer->rejections[0]->getHeaders())->toBe(['Retry-After' => '60'])
        ->and($renderer->rejections[1]->getHeaders())->toBe(['Retry-After' => '7']);
});

it('runs the handler under a max_handler_seconds override and floors it at one second', function (string $option): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));

    $first = $middleware->handle(idempotencyRequest(), static fn () => response('ok', 201), $option);
    $retry = $middleware->handle(idempotencyRequest(), static fn () => response('again', 201), $option);

    expect($first->getStatusCode())->toBe(201)
        ->and($retry->getContent())->toBe('ok')
        ->and($retry->headers->get('Idempotent-Replayed'))->toBe('true');
})->with([
    'within the lock TTL' => ['max_handler_seconds=2'],
    'zero floors to one' => ['max_handler_seconds=0'],
]);

it('rejects a request without Content-Type when JSON is required', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $request = idempotencyRequest();
    $request->headers->remove('Content-Type');
    $runs = 0;

    $response = $middleware->handle($request, static function () use (&$runs) {
        $runs++;

        return response('x');
    });

    expect($response->getStatusCode())->toBe(415)->and($runs)->toBe(0);
});

it('accepts a JSON media type with whitespace before its parameters', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $request = idempotencyRequest();
    $request->headers->set('Content-Type', 'application/json ; charset=utf-8');

    expect($middleware->handle($request, static fn () => response('ok', 201))->getStatusCode())->toBe(201);
});

it('treats an empty credential bucket as no bucket', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver(''));
    $runs = 0;

    $response = $middleware->handle(idempotencyRequest(), static function () use (&$runs) {
        $runs++;

        return response('x');
    });

    expect($response->getStatusCode())->toBe(503)->and($runs)->toBe(0);
});

it('folds the served locale into API route fingerprints and nothing into web ones', function (
    string $path,
    ?string $acceptLanguage,
    ?LocaleResolutionData $resolvedLocale,
    string $expectedSuffix,
): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $request = Request::create($path, 'POST', [], [], [], [
        'HTTP_Idempotency-Key' => '550e8400-e29b-41d4-a716-446655440094',
        'CONTENT_TYPE' => 'application/json',
    ], '{"name":"a"}');

    if ($acceptLanguage !== null) {
        $request->headers->set('Accept-Language', $acceptLanguage);
    }

    if ($resolvedLocale !== null) {
        $request->attributes->set(LocaleNegotiator::ATTRIBUTE, $resolvedLocale);
    }

    $middleware->handle($request, static fn () => response('ok', 201));

    $expectedFingerprint = (new Fingerprinter)->fingerprint($request, 1048576, $expectedSuffix, 'tenant:1');
    $retry = $this->store->claim(
        new IdempotencyScopeData('tenant:1', 'POST', $path),
        '550e8400-e29b-41d4-a716-446655440094',
        $expectedFingerprint,
        new DateTimeImmutable,
        idempotencyContext(),
    );

    expect($retry->outcome)->toBe(ClaimOutcomeEnum::Replay);
})->with([
    'web route ignores even a header-sourced locale' => ['/widgets', 'it', new LocaleResolutionData('it', LocaleSourceEnum::Header, true), ''],
    'API route, unsupported header falls back' => ['/api/widgets', 'fr', null, 'en'],
    'API route, negotiated region tag' => ['/api/widgets', 'it-CH,it;q=0.9', null, 'it'],
]);

it('replays a response whose size equals the response cap', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'), maxResponseBytes: 2);

    $middleware->handle(idempotencyRequest(), static fn () => response('ok', 201));
    $retry = $middleware->handle(idempotencyRequest(), static fn () => response('no', 201));

    expect($retry->getContent())->toBe('ok')
        ->and($retry->headers->get('Idempotent-Replayed'))->toBe('true');
});

it('omits the replay header when its name is null or empty', function (?string $replayHeaderName): void {
    $middleware = makeIdempotencyMiddleware(
        $this->store,
        new FakeCredentialBucketResolver('tenant:1'),
        replayHeaderName: $replayHeaderName,
    );

    $middleware->handle(idempotencyRequest(), static fn () => response('ok', 201));
    $retry = $middleware->handle(idempotencyRequest(), static fn () => response('no', 201));

    expect($retry->getContent())->toBe('ok')
        ->and(array_keys($retry->headers->all()))->not->toContain('')
        ->and($retry->headers->has('Idempotent-Replayed'))->toBeFalse();
})->with([
    'null' => [null],
    'empty' => [''],
]);

it('abandons the claim when the handler itself throws a store exception', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));

    // The handler's own failure propagates: it is not the middleware's store failing.
    expect(fn () => $middleware->handle(idempotencyRequest(), static function (): never {
        throw new IdempotencyStoreException('nested store failure');
    }))->toThrow(IdempotencyStoreException::class, 'nested store failure');

    $retry = $middleware->handle(idempotencyRequest(), static fn () => response('ran', 201));

    expect($retry->getStatusCode())->toBe(201)->and($retry->getContent())->toBe('ran');
});

it('replays a retry whose Accept-Language negotiates to the same served locale', function (?string $firstHeader): void {
    // fr is unsupported and a missing header falls back: both serve the default en.
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $first = idempotencyRequest();
    $first->headers->remove('Accept-Language');

    if ($firstHeader !== null) {
        $first->headers->set('Accept-Language', $firstHeader);
    }

    $retry = idempotencyRequest();
    $retry->headers->set('Accept-Language', 'en');

    $middleware->handle($first, static fn () => response('first', 201));
    $response = $middleware->handle($retry, static fn () => response('second', 201));

    expect($response->getContent())->toBe('first')
        ->and($response->headers->get('Idempotent-Replayed'))->toBe('true');
})->with(['unsupported language' => ['fr'], 'no header' => [null]]);

it('measures the handler budget in exact nanoseconds', function (int $elapsedNanoseconds, int $expectedStatus): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    FakeHighResolutionClock::queue(1_000, 1_000 + $elapsedNanoseconds);

    try {
        $response = $middleware->handle(idempotencyRequest(), static fn () => response('ok', 201));
    } finally {
        FakeHighResolutionClock::reset();
    }

    expect($response->getStatusCode())->toBe($expectedStatus);
})->with([
    'exactly the 55-second budget' => [55_000_000_000, 201],
    'one nanosecond over' => [55_000_000_001, 503],
]);

it('rethrows the handler failure even when abandoning the claim fails too', function (): void {
    $store = new class(new InMemoryIdempotencyStore) implements IdempotencyStoreContract
    {
        public function __construct(private InMemoryIdempotencyStore $inner) {}

        public function claim(IdempotencyScopeData $scope, string $key, string $fingerprint, DateTimeImmutable $now, IdempotencyContextData $context): IdempotencyClaimData
        {
            return $this->inner->claim($scope, $key, $fingerprint, $now, $context);
        }

        public function complete(IdempotencyClaimData $claim, ReplayableResponseData $response, DateTimeImmutable $now): void
        {
            $this->inner->complete($claim, $response, $now);
        }

        public function sealUnreplayable(IdempotencyClaimData $claim, DateTimeImmutable $now): void
        {
            $this->inner->sealUnreplayable($claim, $now);
        }

        public function abandon(IdempotencyClaimData $claim, DateTimeImmutable $now): void
        {
            throw new IdempotencyStoreException('cache down');
        }
    };
    $middleware = makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'));

    expect(fn () => $middleware->handle(idempotencyRequest(), static function (): never {
        throw new RuntimeException('handler failed');
    }))->toThrow(RuntimeException::class, 'handler failed');
});

it('rejects a replayable option that is not true or false instead of replaying secrets', function (string $option): void {
    // Red-team finding: replayable=0 used to mean "replayable" and replayed the first secret.
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $runs = 0;

    expect(fn () => $middleware->handle(idempotencyRequest(), static function () use (&$runs) {
        $runs++;

        return response('SECRET', 201);
    }, $option))->toThrow(InvalidArgumentException::class, 'replayable must be true or false');

    expect($runs)->toBe(0);
})->with(['replayable=0', 'replayable=no', 'replayable=off', 'replayable=', 'replayable=1']);

it('accepts replayable=true in any letter case', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));

    $middleware->handle(idempotencyRequest(), static fn () => response('first', 201), 'replayable=TRUE');
    $retry = $middleware->handle(idempotencyRequest(), static fn () => response('second', 201), 'replayable=True');

    expect($retry->getContent())->toBe('first');
});

it('answers a cache outage with 503 and Retry-After, without running the handler', function (): void {
    $repository = new FaultyCacheRepository(new ArrayStore);
    $repository->isGetThrowing = true;
    $store = new CacheIdempotencyStore($repository, 3600, 60, 5);
    $middleware = makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'), staleAfterSeconds: 7);
    $runs = 0;

    $response = $middleware->handle(idempotencyRequest(), static function () use (&$runs) {
        $runs++;

        return response('x', 201);
    });

    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('7')
        ->and($runs)->toBe(0);
});

it('refuses unknown, misspelled or duplicated options instead of replaying secrets', function (array $options, string $message): void {
    // Review of #21: an unrecognised option was ignored, so a typo left the route replayable.
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $runs = 0;

    expect(fn () => $middleware->handle(idempotencyRequest(), static function () use (&$runs) {
        $runs++;

        return response('SECRET', 201);
    }, ...$options))->toThrow(InvalidArgumentException::class, $message);

    expect($runs)->toBe(0);
})->with([
    'capitalised key' => [['Replayable=false'], 'Unknown idempotency middleware option'],
    'space before =' => [['replayable =false'], 'Unknown idempotency middleware option'],
    'misspelled key' => [['replayble=false'], 'Unknown idempotency middleware option'],
    'empty option' => [['required', ''], 'Unknown idempotency middleware option'],
    'value on a flag' => [['required=true'], 'Unknown idempotency middleware option'],
    'flag without value' => [['replayable'], 'Unknown idempotency middleware option'],
    'replayable twice' => [['replayable=false', 'replayable=true'], 'given twice'],
    'required and optional' => [['required', 'optional'], 'given twice'],
    'max_handler_seconds twice' => [['max_handler_seconds=5', 'max_handler_seconds=6'], 'given twice'],
    'max_handler_seconds not a number' => [['max_handler_seconds=abc'], 'max_handler_seconds must be an integer'],
    'a second = in the value' => [['replayable=false=true'], 'replayable must be true or false'],
]);

it('trims each option, as Laravel keeps the space after a comma', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));

    $middleware->handle(idempotencyRequest(), static fn () => response('SECRET-FIRST', 201), 'required', ' replayable=false');
    $second = $middleware->handle(idempotencyRequest(), static fn () => response('SECRET-SECOND', 201), 'required', ' replayable=false');

    expect($second->getStatusCode())->toBe(409)
        ->and($second->getContent())->not->toContain('SECRET-')
        ->and($second->headers->has('Idempotent-Replayed'))->toBeFalse();
});

it('keeps the handler response when abandoning the claim fails', function (): void {
    $store = new class(new InMemoryIdempotencyStore) implements IdempotencyStoreContract
    {
        public function __construct(private InMemoryIdempotencyStore $inner) {}

        public function claim(IdempotencyScopeData $scope, string $key, string $fingerprint, DateTimeImmutable $now, IdempotencyContextData $context): IdempotencyClaimData
        {
            return $this->inner->claim($scope, $key, $fingerprint, $now, $context);
        }

        public function complete(IdempotencyClaimData $claim, ReplayableResponseData $response, DateTimeImmutable $now): void
        {
            $this->inner->complete($claim, $response, $now);
        }

        public function sealUnreplayable(IdempotencyClaimData $claim, DateTimeImmutable $now): void
        {
            $this->inner->sealUnreplayable($claim, $now);
        }

        public function abandon(IdempotencyClaimData $claim, DateTimeImmutable $now): void
        {
            throw new IdempotencyStoreException('lock release failed');
        }
    };
    $middleware = makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'));

    // A 500 from the handler is not stored: the claim is abandoned, and that fails too.
    $response = $middleware->handle(idempotencyRequest(), static fn () => response('handler broke', 500));

    expect($response->getStatusCode())->toBe(500)
        ->and($response->getContent())->toBe('handler broke');
});

it('hands the store the key format, fingerprint version and request id of the claim', function (): void {
    $store = new class(new InMemoryIdempotencyStore) implements IdempotencyStoreContract
    {
        public ?IdempotencyContextData $context = null;

        public function __construct(private InMemoryIdempotencyStore $inner) {}

        public function claim(IdempotencyScopeData $scope, string $key, string $fingerprint, DateTimeImmutable $now, IdempotencyContextData $context): IdempotencyClaimData
        {
            $this->context = $context;

            return $this->inner->claim($scope, $key, $fingerprint, $now, $context);
        }

        public function complete(IdempotencyClaimData $claim, ReplayableResponseData $response, DateTimeImmutable $now): void
        {
            $this->inner->complete($claim, $response, $now);
        }

        public function sealUnreplayable(IdempotencyClaimData $claim, DateTimeImmutable $now): void
        {
            $this->inner->sealUnreplayable($claim, $now);
        }

        public function abandon(IdempotencyClaimData $claim, DateTimeImmutable $now): void
        {
            $this->inner->abandon($claim, $now);
        }
    };
    app(RequestIdResolver::class)->bind(Request::create('/api/widgets', 'POST', server: ['HTTP_X_REQUEST_ID' => 'ignored-untrusted']));
    $currentRequestId = app(RequestIdResolver::class)->current()?->value;

    makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'))
        ->handle(idempotencyRequest(), static fn () => response('ok', 201));

    expect($store->context?->keyFormat)->toBe(IdempotencyKeyFormatEnum::Uuid)
        ->and($store->context?->fingerprintVersion)->toBe(Fingerprinter::VERSION)
        ->and($currentRequestId)->not->toBeNull()
        ->and($store->context?->requestId)->toBe($currentRequestId);
});

/**
 * An in-memory store that remembers the context of the last claim.
 */
function contextCapturingStore(): IdempotencyStoreContract
{
    return new class(new InMemoryIdempotencyStore) implements IdempotencyStoreContract
    {
        public ?IdempotencyContextData $context = null;

        public function __construct(private InMemoryIdempotencyStore $inner) {}

        public function claim(IdempotencyScopeData $scope, string $key, string $fingerprint, DateTimeImmutable $now, IdempotencyContextData $context): IdempotencyClaimData
        {
            $this->context = $context;

            return $this->inner->claim($scope, $key, $fingerprint, $now, $context);
        }

        public function complete(IdempotencyClaimData $claim, ReplayableResponseData $response, DateTimeImmutable $now): void
        {
            $this->inner->complete($claim, $response, $now);
        }

        public function sealUnreplayable(IdempotencyClaimData $claim, DateTimeImmutable $now): void
        {
            $this->inner->sealUnreplayable($claim, $now);
        }

        public function abandon(IdempotencyClaimData $claim, DateTimeImmutable $now): void
        {
            $this->inner->abandon($claim, $now);
        }
    };
}

it('leaves an unstorable request id out of the claim context instead of failing the request', function (string $requestId): void {
    // A custom IdGeneratorContract or accept_pattern can produce ids the record cannot hold.
    $store = contextCapturingStore();
    Context::add(RequestIdResolver::VISIBLE_CONTEXT_KEY, $requestId);

    $response = makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'))
        ->handle(idempotencyRequest(), static fn () => response('ok', 201));

    expect($response->getStatusCode())->toBe(201)
        ->and($store->context?->requestId)->toBeNull();
})->with([
    '129 characters' => [str_repeat('r', 129)],
    'outside the request-id alphabet' => ["req\xC3\x28-invalid-utf8"],
]);

it('keeps a storable request id in the claim context', function (): void {
    Context::add(RequestIdResolver::VISIBLE_CONTEXT_KEY, str_repeat('r', 128));
    $store = contextCapturingStore();

    makeIdempotencyMiddleware($store, new FakeCredentialBucketResolver('tenant:1'))
        ->handle(idempotencyRequest(), static fn () => response('ok', 201));

    expect($store->context?->requestId)->toBe(str_repeat('r', 128));
});

it('stores a bucket too long for its column under a hash of it', function (): void {
    // Review of #22: buckets over 128 characters used to fail every write on strict engines.
    $longBucket = str_repeat('b', 200);
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver($longBucket));

    $middleware->handle(idempotencyRequest(), static fn () => response('first', 201));
    $hashedScope = new IdempotencyScopeData('v1:sha256:'.hash('sha256', $longBucket), 'POST', '/api/widgets');

    expect($this->store->claim($hashedScope, '550e8400-e29b-41d4-a716-446655440010', 'other', new DateTimeImmutable, idempotencyContext())->outcome)
        ->toBe(ClaimOutcomeEnum::Mismatch)
        ->and($middleware->handle(idempotencyRequest(), static fn () => response('second', 201))->getContent())->toBe('first');
});

it('keeps a bucket of exactly 128 characters as it is', function (): void {
    $bucket = str_repeat('b', 128);
    makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver($bucket))
        ->handle(idempotencyRequest(), static fn () => response('first', 201));

    expect($this->store->claim(new IdempotencyScopeData($bucket, 'POST', '/api/widgets'), '550e8400-e29b-41d4-a716-446655440010', 'other', new DateTimeImmutable, idempotencyContext())->outcome)
        ->toBe(ClaimOutcomeEnum::Mismatch);
});

it('refuses a structured-syntax suffix with no subtype before it', function (string $contentType): void {
    // RFC 6839 §3.1 needs a non-empty subtype name before "+json".
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $request = idempotencyRequest();
    $request->headers->set('Content-Type', $contentType);

    expect($middleware->handle($request, static fn () => response('x', 201))->getStatusCode())->toBe(415);
})->with(['application/+json', 'application/ +json', 'application/a b+json']);

it('names both accepted JSON media types in the 415 message', function (string $locale, string $expected): void {
    $middleware = makeIdempotencyMiddleware(
        $this->store,
        new FakeCredentialBucketResolver('tenant:1'),
        errorRenderer: new JsonErrorRenderer(null, app('translator')),
    );
    $request = idempotencyRequest();
    $request->headers->set('Content-Type', 'text/plain');
    $request->setLocale($locale);

    expect($middleware->handle($request, static fn () => response('x', 201))->getData(true)['message'])->toBe($expected);
})->with([
    'en' => ['en', 'Idempotent routes require Content-Type: application/json or application/*+json.'],
    'it' => ['it', 'Le route idempotenti richiedono Content-Type: application/json oppure application/*+json.'],
]);

it('rejects a route budget longer than the stale window', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'), staleAfterSeconds: 8);
    $handler = static fn () => response('ok');

    expect(fn () => $middleware->handle(idempotencyRequest(), $handler, 'max_handler_seconds=9'))
        ->toThrow(InvalidArgumentException::class, 'max_handler_seconds must not exceed');
    expect($middleware->handle(idempotencyRequest(), $handler, 'max_handler_seconds=8')->getStatusCode())->toBe(200);
});

it('refuses to replay an earlier payload after the route has disabled replay', function (): void {
    $middleware = makeIdempotencyMiddleware($this->store, new FakeCredentialBucketResolver('tenant:1'));
    $middleware->handle(idempotencyRequest(), static fn () => response('previous payload', 201));

    $later = $middleware->handle(idempotencyRequest(), static fn () => throw new RuntimeException('Handler must not run'), 'replayable=false');

    expect($later->getStatusCode())->toBe(409)
        ->and($later->getContent())->not->toContain('previous payload');
});
