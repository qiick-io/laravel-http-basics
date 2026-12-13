<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Qiick\HttpBasics\Contracts\CspPolicyBuilderContract;
use Qiick\HttpBasics\Security\CspModeEnum;
use Qiick\HttpBasics\Security\SecurityHeaderBuilder;
use Qiick\HttpBasics\Security\SecurityHeadersPolicyData;
use Qiick\HttpBasics\Security\SetSecurityHeadersMiddleware;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

use function Qiick\HttpBasics\Testing\assertSecurityHeaders;

beforeEach(function (): void {
    $this->app->instance(CspPolicyBuilderContract::class, new class implements CspPolicyBuilderContract
    {
        public function build(Request $request): string
        {
            return "default-src 'self'; frame-ancestors 'none'";
        }
    });

    $this->app->instance(SecurityHeadersPolicyData::class, new SecurityHeadersPolicyData(
        cspMode: CspModeEnum::Enforce,
        apiRoutePatterns: ['api/*', 'mcp', 'mcp/*'],
    ));

    $this->app->forgetInstance(SecurityHeaderBuilder::class);
    $this->app->forgetInstance(SetSecurityHeadersMiddleware::class);

    Route::middleware(SetSecurityHeadersMiddleware::class)->get('/dashboard', function () {
        return response('ok', 200);
    });

    Route::middleware(SetSecurityHeadersMiddleware::class)->get('/api/items', function () {
        return response()->json(['ok' => true]);
    });

    Route::middleware(SetSecurityHeadersMiddleware::class)->get('/dashboard/boom', function () {
        abort(500, 'nope');
    });
});

it('sets defense headers on web responses', function (): void {
    $response = $this->get('/dashboard');

    $response->assertOk();
    assertSecurityHeaders($response->baseResponse);
});

it('sets baseline only on API routes', function (): void {
    $response = $this->get('/api/items');

    $response->assertOk();
    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin')
        ->and($response->headers->get('Permissions-Policy'))->not->toBeNull()
        ->and($response->headers->get('X-Frame-Options'))->toBeNull()
        ->and($response->headers->get('Content-Security-Policy'))->toBeNull();
});

it('keeps an existing CSP and adds no CSP-RO either', function (): void {
    $this->app->instance(SecurityHeadersPolicyData::class, new SecurityHeadersPolicyData(
        cspMode: CspModeEnum::Both,
        csp: "default-src 'self'",
        cspReportOnly: "default-src 'none'",
        apiRoutePatterns: ['api/*', 'mcp', 'mcp/*'],
    ));
    $this->app->forgetInstance(SetSecurityHeadersMiddleware::class);

    Route::middleware(SetSecurityHeadersMiddleware::class)->get('/dashboard/sandbox', function () {
        return response('ok', 200)->header('Content-Security-Policy', "default-src 'none'");
    });

    $response = $this->get('/dashboard/sandbox');

    $response->assertOk();
    expect($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'")
        ->and($response->headers->get('Content-Security-Policy-Report-Only'))->toBeNull();
});

it('adds no CSP of either kind when CSP-RO is already present', function (): void {
    $this->app->instance(SecurityHeadersPolicyData::class, new SecurityHeadersPolicyData(
        cspMode: CspModeEnum::Both,
        csp: "default-src 'self'",
        cspReportOnly: "default-src 'none'",
        apiRoutePatterns: ['api/*', 'mcp', 'mcp/*'],
    ));
    $this->app->forgetInstance(SetSecurityHeadersMiddleware::class);

    Route::middleware(SetSecurityHeadersMiddleware::class)->get('/dashboard/sandbox-ro', function () {
        return response('ok', 200)->header('Content-Security-Policy-Report-Only', "default-src 'none'");
    });

    $response = $this->get('/dashboard/sandbox-ro');

    $response->assertOk();
    expect($response->headers->get('Content-Security-Policy'))->toBeNull()
        ->and($response->headers->get('Content-Security-Policy-Report-Only'))->toBe("default-src 'none'");
});

it('carries security headers on a maintenance 503 when prepended globally', function (): void {
    $kernel = $this->app->make(Kernel::class);
    $kernel->prependMiddleware(PreventRequestsDuringMaintenance::class);
    $kernel->prependMiddleware(SetSecurityHeadersMiddleware::class);

    $this->app->maintenanceMode()->activate([]);

    try {
        $response = $this->get('/dashboard');
        $response->assertStatus(503);
        assertSecurityHeaders($response->baseResponse);
    } finally {
        $this->app->maintenanceMode()->deactivate();
    }
});

it('applies headers to error responses without buffering a body', function (): void {
    $response = $this->get('/dashboard/boom');

    $response->assertStatus(500);
    assertSecurityHeaders($response->baseResponse);
});

it('applies headers to streamed responses without reading the body', function (): void {
    $hasStreamed = false;
    Route::middleware(SetSecurityHeadersMiddleware::class)->get('/dashboard/stream', function () use (&$hasStreamed) {
        return new StreamedResponse(function () use (&$hasStreamed): void {
            $hasStreamed = true;
            echo 'chunk';
        });
    });

    $response = $this->get('/dashboard/stream');

    $response->assertOk();
    expect($hasStreamed)->toBeFalse();
    assertSecurityHeaders($response->baseResponse);
});

it('S6 adds headers while preserving binary responses and redirects', function (): void {
    Route::middleware(SetSecurityHeadersMiddleware::class)->group(function (): void {
        Route::get('/dashboard/download', static fn () => new BinaryFileResponse(__FILE__));
        Route::get('/dashboard/redirect', static fn () => redirect('/dashboard'));
    });

    $fileResponse = $this->get('/dashboard/download');
    $redirectResponse = $this->get('/dashboard/redirect');

    $fileResponse->assertOk();
    expect($fileResponse->baseResponse)->toBeInstanceOf(BinaryFileResponse::class)
        ->and($fileResponse->baseResponse->getContent())->toBeFalse();
    assertSecurityHeaders($fileResponse->baseResponse);
    $redirectResponse->assertRedirect('/dashboard');
    assertSecurityHeaders($redirectResponse->baseResponse);
});

it('has no off switch: the retired enabled key still sends the headers', function (): void {
    config(['http-basics.security.enabled' => false]);
    $this->app->forgetInstance(SecurityHeadersPolicyData::class);
    $this->app->forgetInstance(SetSecurityHeadersMiddleware::class);

    Route::middleware(SetSecurityHeadersMiddleware::class)->get('/dashboard/off', function () {
        return response('ok', 200);
    });

    $response = $this->get('/dashboard/off');

    $response->assertOk();
    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('Content-Security-Policy'))->not->toBeNull()
        ->and((require dirname(__DIR__, 2).'/config/http-basics.php')['security'])->not->toHaveKey('enabled');
});

it('sends configured HSTS on HTTPS API and web responses', function (): void {
    config(['http-basics.security.hsts.max_age_seconds' => 31536000]);
    $this->app->forgetInstance(SecurityHeadersPolicyData::class);

    Route::get('/api/hsts', static fn () => response()->json([]))->middleware(SetSecurityHeadersMiddleware::class);
    Route::get('/web-hsts', static fn () => response('ok'))->middleware(SetSecurityHeadersMiddleware::class);

    $this->get('https://localhost/api/hsts')->assertHeader('Strict-Transport-Security', 'max-age=31536000')
        ->assertHeaderMissing('Content-Security-Policy');
    $this->get('https://localhost/web-hsts')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    $this->get('http://localhost/api/hsts')->assertHeaderMissing('Strict-Transport-Security');
});
