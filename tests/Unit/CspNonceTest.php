<?php

declare(strict_types=1);

/*
 * A strict CSP with a per-request nonce, handed to Vite, and
 * optional script hashes; 'strict-dynamic' only alongside a nonce.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Vite;
use Qiick\HttpBasics\Contracts\CspNonceProviderContract;
use Qiick\HttpBasics\Contracts\CspPolicyBuilderContract;
use Qiick\HttpBasics\Laravel\HttpBasicsServiceProvider;
use Qiick\HttpBasics\Security\RequestCspNonceProvider;
use Qiick\HttpBasics\Security\SecurityHeaderBuilder;
use Qiick\HttpBasics\Security\SecurityHeadersPolicyData;
use Qiick\HttpBasics\Security\SetSecurityHeadersMiddleware;
use Qiick\HttpBasics\Security\StrictCspPolicyBuilder;
use Qiick\HttpBasics\Security\ViteFriendlyCspPolicyBuilder;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stand-in for Laravel's Vite: records the nonce it was handed.
 */
final class NonceRecordingVite
{
    public ?string $nonce = null;

    public function useCspNonce(?string $nonce = null): string
    {
        return $this->nonce = $nonce ?? 'generated';
    }
}

/**
 * A provider that always answers the same nonce, to pin exact policies.
 */
function fixedNonceProvider(string $nonce): CspNonceProviderContract
{
    return new class($nonce) implements CspNonceProviderContract
    {
        public function __construct(private string $nonce) {}

        public function nonceFor(Request $request): string
        {
            return $this->nonce;
        }
    };
}

function scriptSourceOf(string $policy): string
{
    preg_match('/(?:^|; )script-src ([^;]*)/', $policy, $match);

    return $match[1] ?? '';
}

it('gives one request one nonce of 128 random bits, and another request another', function (): void {
    $provider = new RequestCspNonceProvider;
    $first = Request::create('/');
    $second = Request::create('/');

    $nonce = $provider->nonceFor($first);

    expect($provider->nonceFor($first))->toBe($nonce)
        ->and(strlen((string) base64_decode($nonce, true)))->toBe(16)
        ->and($provider->nonceFor($second))->not->toBe($nonce);
});

it('builds a strict script-src around the nonce, without unsafe-eval', function (): void {
    $builder = new ViteFriendlyCspPolicyBuilder(fixedNonceProvider('abc123=='));

    expect(scriptSourceOf($builder->build(Request::create('/'))))
        ->toBe("'self' 'nonce-abc123==' 'strict-dynamic' 'unsafe-inline'");
});

it('adds configured script hashes, with strict-dynamic only next to a nonce', function (): void {
    $hashes = ['sha256-AbC+/9=', 'sha384-xyz'];

    expect(scriptSourceOf((new ViteFriendlyCspPolicyBuilder(null, $hashes))->build(Request::create('/'))))
        ->toBe("'self' 'unsafe-inline' 'unsafe-eval' 'sha256-AbC+/9=' 'sha384-xyz'")
        ->and(scriptSourceOf((new ViteFriendlyCspPolicyBuilder(fixedNonceProvider('n0nce'), $hashes))->build(Request::create('/'))))
        ->toBe("'self' 'nonce-n0nce' 'strict-dynamic' 'sha256-AbC+/9=' 'sha384-xyz' 'unsafe-inline'");
});

it('keeps the policy without a nonce or hashes exactly as before', function (): void {
    expect(scriptSourceOf((new ViteFriendlyCspPolicyBuilder)->build(Request::create('/'))))
        ->toBe("'self' 'unsafe-inline' 'unsafe-eval'");
});

it('hands the request nonce to Vite and sends it in the CSP when nonces are on', function (): void {
    Facade::setFacadeApplication(app());
    $vite = new NonceRecordingVite;
    Vite::swap($vite);
    $nonces = new RequestCspNonceProvider;
    $middleware = new SetSecurityHeadersMiddleware(
        new SecurityHeaderBuilder(new ViteFriendlyCspPolicyBuilder($nonces)),
        new SecurityHeadersPolicyData(shouldIssueCspNonce: true),
        $nonces,
    );
    $request = Request::create('/dashboard');
    $seenByHandler = null;

    $response = $middleware->handle($request, function () use ($vite, &$seenByHandler): Response {
        // Templates render inside the handler: Vite must know the nonce by then.
        $seenByHandler = $vite->nonce;

        return new Response('page');
    });

    expect($seenByHandler)->toBe($nonces->nonceFor($request))
        ->and($response->headers->get('Content-Security-Policy'))->toContain("'nonce-".$nonces->nonceFor($request)."'");

    Vite::clearResolvedInstance();
});

it('leaves Vite alone when nonces are off', function (): void {
    Facade::setFacadeApplication(app());
    $vite = new NonceRecordingVite;
    Vite::swap($vite);
    $middleware = new SetSecurityHeadersMiddleware(
        new SecurityHeaderBuilder(new ViteFriendlyCspPolicyBuilder),
        new SecurityHeadersPolicyData,
        new RequestCspNonceProvider,
    );

    $middleware->handle(Request::create('/dashboard'), static fn (): Response => new Response('page'));

    expect($vite->nonce)->toBeNull();

    Vite::clearResolvedInstance();
});

it('still answers when no Vite is bound', function (): void {
    Facade::setFacadeApplication(app());
    Vite::clearResolvedInstance();
    app()->offsetUnset(Illuminate\Foundation\Vite::class);
    app()->bind(Illuminate\Foundation\Vite::class, static fn () => throw new RuntimeException('no vite'));
    $nonces = new RequestCspNonceProvider;
    $middleware = new SetSecurityHeadersMiddleware(
        new SecurityHeaderBuilder(new ViteFriendlyCspPolicyBuilder($nonces)),
        new SecurityHeadersPolicyData(shouldIssueCspNonce: true),
        $nonces,
    );

    expect($middleware->handle(Request::create('/dashboard'), static fn (): Response => new Response('page'))->getStatusCode())->toBe(200);
});

it('wires nonces and script hashes from config', function (): void {
    config([
        'http-basics.security.csp.nonce' => true,
        'http-basics.security.csp.script_hashes' => ['sha256-AbC+/9='],
    ]);
    $request = Request::create('/');

    expect(app(SecurityHeadersPolicyData::class)->shouldIssueCspNonce)->toBeTrue()
        ->and(scriptSourceOf(app(CspPolicyBuilderContract::class)->build($request)))
        ->toBe("'self' 'nonce-".app(CspNonceProviderContract::class)->nonceFor($request)."' 'strict-dynamic' 'sha256-AbC+/9=' 'unsafe-inline'");
});

it('refuses a script hash that is not a CSP hash source, at boot', function (string $hash): void {
    config(['http-basics.security.csp.script_hashes' => [$hash]]);

    /** @var HttpBasicsServiceProvider $provider */
    $provider = app()->getProvider(HttpBasicsServiceProvider::class);

    expect(fn () => $provider->boot())
        ->toThrow(InvalidArgumentException::class, 'http-basics.security.csp.script_hashes must hold sha256-, sha384- or sha512- base64 hashes.');
})->with(['md5-abc', "sha256-abc' 'unsafe-eval", 'sha256-']);

it('refuses a handler that does not return a Symfony response', function (): void {
    $middleware = new SetSecurityHeadersMiddleware(new SecurityHeaderBuilder(new ViteFriendlyCspPolicyBuilder), new SecurityHeadersPolicyData);

    expect(fn () => $middleware->handle(Request::create('/'), static fn (): string => 'not a response'))
        ->toThrow(UnexpectedValueException::class);
});

it('keeps the Vite dev server origin in a strict script-src', function (): void {
    Facade::setFacadeApplication(app());
    Vite::swap(new class
    {
        public function devServerUrl(): string
        {
            return 'http://vite.test:5173';
        }
    });

    try {
        $policy = (new ViteFriendlyCspPolicyBuilder(fixedNonceProvider('n0nce')))->build(Request::create('/'));
    } finally {
        Vite::clearResolvedInstance();
    }

    expect(scriptSourceOf($policy))->toBe("'self' 'nonce-n0nce' 'strict-dynamic' http://vite.test:5173 'unsafe-inline'");
});

it('refuses script hashes that are not a list, at boot', function (): void {
    config([
        'http-basics.security.csp.nonce' => true,
        'http-basics.security.csp.script_hashes' => 'sha256-AbC+/9=',
    ]);

    expect(fn () => bootProvider())
        ->toThrow(InvalidArgumentException::class, 'http-basics.security.csp.script_hashes must be a list of hashes.');
});

it('refuses script hashes without the nonce, at boot', function (): void {
    // A hash makes CSP2+ browsers ignore 'unsafe-inline', so every other inline script would stop running.
    config([
        'http-basics.security.csp.nonce' => false,
        'http-basics.security.csp.script_hashes' => ['sha256-AbC+/9='],
    ]);

    expect(fn () => bootProvider())
        ->toThrow(InvalidArgumentException::class, 'http-basics.security.csp.script_hashes needs http-basics.security.csp.nonce: without it a hash turns off \'unsafe-inline\' for every other inline script.');
});

it('refuses a script hash that is not a CSP hash source when the builder is made', function (): void {
    // The boot check misses a config()->set() after boot and a builder made by hand.
    expect(fn () => new ViteFriendlyCspPolicyBuilder(fixedNonceProvider('n0nce'), ["sha256-abc' 'unsafe-eval"]))
        ->toThrow(InvalidArgumentException::class, 'http-basics.security.csp.script_hashes must hold sha256-, sha384- or sha512- base64 hashes.');
});

it('builds the ASVS Level 2 policy: nonce, strict-dynamic, base-uri none, object-src none', function (): void {
    $policy = (new StrictCspPolicyBuilder(fixedNonceProvider('n0nce'), ['sha256-AbC+/9=']))->build(Request::create('/'));

    expect($policy)->toBe(
        "default-src 'self'; script-src 'nonce-n0nce' 'strict-dynamic' 'sha256-AbC+/9='; style-src 'self' 'unsafe-inline'; "
        ."img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self' ws: wss: http: https:; "
        ."media-src 'self' blob:; worker-src 'self' blob:; frame-ancestors 'none'; base-uri 'none'; "
        ."form-action 'self'; object-src 'none'",
    )
        ->and(scriptSourceOf($policy))->not->toContain("'unsafe-inline'")
        ->and(scriptSourceOf($policy))->not->toContain("'unsafe-eval'");
});

it('refuses a strict Vite-friendly builder without a nonce provider', function (): void {
    expect(fn () => new ViteFriendlyCspPolicyBuilder(null, [], isStrict: true))
        ->toThrow(InvalidArgumentException::class, 'The strict CSP profile needs a nonce provider.');
});

/**
 * Runs one request through the container's middleware with the strict profile on.
 *
 * @param  array<string, string>  $responseHeaders  headers the handler (or an inner middleware) already set
 */
function strictResponse(string $mode, array $responseHeaders = [], bool $shouldKeepResponseCsp = false): Response
{
    config([
        'http-basics.security.csp.profile' => 'strict',
        'http-basics.security.csp.mode' => $mode,
        'http-basics.security.csp.nonce' => false,
    ]);
    $request = Request::create('/dashboard');

    if ($shouldKeepResponseCsp) {
        $request->attributes->set(SecurityHeaderBuilder::KEEP_RESPONSE_CSP_ATTRIBUTE, true);
    }

    return app(SetSecurityHeadersMiddleware::class)->handle($request, static fn (): Response => new Response('page', 200, $responseHeaders));
}

it('turns the nonce on for the strict profile and hands it to Vite', function (): void {
    Facade::setFacadeApplication(app());
    $vite = new NonceRecordingVite;
    Vite::swap($vite);

    try {
        $response = strictResponse('enforce');
    } finally {
        Vite::clearResolvedInstance();
    }

    expect($vite->nonce)->not->toBeNull()
        ->and($response->headers->get('Content-Security-Policy'))->toContain("'nonce-{$vite->nonce}' 'strict-dynamic'");
});

it('sends the strict policy in each csp mode', function (string $mode, bool $isEnforced, bool $isReported): void {
    $response = strictResponse($mode);

    expect($response->headers->has('Content-Security-Policy'))->toBe($isEnforced)
        ->and($response->headers->has('Content-Security-Policy-Report-Only'))->toBe($isReported);

    foreach (['Content-Security-Policy', 'Content-Security-Policy-Report-Only'] as $headerName) {
        if ($response->headers->has($headerName)) {
            expect($response->headers->get($headerName))->toContain("base-uri 'none'")->toContain("'strict-dynamic'");
        }
    }
})->with([
    'enforce' => ['enforce', true, false],
    'report-only' => ['report-only', false, true],
    'both' => ['both', true, true],
]);

it('keeps enforcing strict when another middleware already set a report-only header', function (): void {
    $response = strictResponse('enforce', ['Content-Security-Policy-Report-Only' => "default-src 'none'; report-uri /telemetry"]);

    expect($response->headers->get('Content-Security-Policy'))->toContain("base-uri 'none'")
        ->and($response->headers->get('Content-Security-Policy-Report-Only'))->toBe("default-src 'none'; report-uri /telemetry");
});

it('replaces a response csp under strict unless the request opted out', function (): void {
    $relaxedPolicy = "script-src 'self' https://widgets.example";

    $ordinary = strictResponse('enforce', ['Content-Security-Policy' => $relaxedPolicy]);
    $relaxed = strictResponse('enforce', ['Content-Security-Policy' => $relaxedPolicy], shouldKeepResponseCsp: true);

    expect($ordinary->headers->get('Content-Security-Policy'))->toContain("base-uri 'none'")
        ->and($relaxed->headers->get('Content-Security-Policy'))->toBe($relaxedPolicy);
});

it('accepts script hashes with the strict profile alone, and refuses an unknown profile, at boot', function (): void {
    config([
        'http-basics.security.csp.profile' => 'strict',
        'http-basics.security.csp.script_hashes' => ['sha256-AbC+/9='],
    ]);

    bootProvider();

    config(['http-basics.security.csp.profile' => 'loose']);

    expect(fn () => bootProvider())
        ->toThrow(InvalidArgumentException::class, 'http-basics.security.csp.profile must be vite or strict.');
});

it('refuses a global csp override with the strict profile, at boot', function (string $overrideKey): void {
    config([
        'http-basics.security.csp.profile' => 'strict',
        'http-basics.security.csp.'.$overrideKey => "default-src 'self'",
    ]);

    expect(fn () => bootProvider())
        ->toThrow(InvalidArgumentException::class, "http-basics.security.csp.{$overrideKey} cannot be set with http-basics.security.csp.profile strict");
})->with(['policy', 'report_only_policy']);
