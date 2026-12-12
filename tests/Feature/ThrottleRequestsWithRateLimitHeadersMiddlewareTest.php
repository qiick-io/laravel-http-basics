<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\Repository;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Qiick\HttpBasics\Http\ThrottleRequestsWithRateLimitHeadersMiddleware;

beforeEach(function (): void {
    config()->set('cache.default', 'array');
    $this->freezeSecond();
});

it('sends RateLimit-Policy and RateLimit next to the deprecated X-RateLimit fields', function (): void {
    RateLimiter::for('api', fn (Request $request) => Limit::perMinute(3)->by((string) $request->ip()));
    Route::middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('api'))->get('/api/v1/ping', fn () => 'pong');

    $this->get('/api/v1/ping');
    $response = $this->get('/api/v1/ping');

    $response->assertOk()
        ->assertHeader('RateLimit-Policy', '"api";q=3;w=60')
        ->assertHeader('RateLimit', '"api";a=1;w=60')
        ->assertHeader('X-RateLimit-Limit', '3')
        ->assertHeader('X-RateLimit-Remaining', '1');
});

it('sends a=0 with Retry-After on the 429', function (): void {
    RateLimiter::for('api', fn (Request $request) => Limit::perMinute(1)->by((string) $request->ip()));
    Route::middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('api'))->get('/api/v1/ping', fn () => 'pong');

    $this->get('/api/v1/ping')->assertOk();
    $this->travel(20)->seconds();
    $response = $this->get('/api/v1/ping');

    $response->assertTooManyRequests()
        ->assertHeader('Retry-After', '40')
        ->assertHeader('RateLimit-Policy', '"api";q=1;w=60')
        ->assertHeader('RateLimit', '"api";a=0;w=40')
        ->assertHeader('X-RateLimit-Remaining', '0');
});

it('adds the fields to a 429 built by a limiter response callback', function (): void {
    RateLimiter::for('api', fn (Request $request) => Limit::perMinute(1)->by((string) $request->ip())
        ->response(fn (Request $request, array $headers) => response('slow down', 429, $headers)));
    Route::middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('api'))->get('/api/v1/ping', fn () => 'pong');

    $this->get('/api/v1/ping');
    $response = $this->get('/api/v1/ping');

    $response->assertTooManyRequests()
        ->assertSee('slow down')
        ->assertHeader('Retry-After', '60')
        ->assertHeader('RateLimit', '"api";a=0;w=60');
});

it('lists one policy per limit, and never the limit key', function (): void {
    RateLimiter::for('api', fn (Request $request) => [
        'minute' => Limit::perMinute(10)->by('user-secret-42'),
        'day' => Limit::perDay(1000)->by('user-secret-42'),
        'second' => Limit::perSecond(20)->by('user-secret-42'),
        'unwindowed' => new Limit('user-secret-42', 30, 0),
    ]);
    Route::middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('api'))->get('/api/v1/ping', fn () => 'pong');

    $response = $this->get('/api/v1/ping');

    $response->assertHeader('RateLimit-Policy', '"api";q=10;w=60, "api-2";q=1000;w=86400, "api-3";q=20;w=1, "api-4";q=30')
        ->assertHeader('RateLimit', '"api";a=9;w=60, "api-2";a=999;w=86400, "api-3";a=19;w=1, "api-4";a=30;w=0');
    expect(implode("\n", $response->baseResponse->headers->allPreserveCase()['RateLimit'] ?? []))->not->toContain('secret');
});

it('names the policy default for throttle:max,minutes', function (): void {
    Route::middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::with(5, 1))->get('/api/v1/ping', fn () => 'pong');

    $this->get('/api/v1/ping')
        ->assertHeader('RateLimit-Policy', '"default";q=5;w=60')
        ->assertHeader('RateLimit', '"default";a=4;w=60');
});

it('escapes a limiter name into a valid Structured Field String', function (): void {
    RateLimiter::for("a\"b\\c\u{e9}", fn () => Limit::perMinute(2));
    Route::middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using("a\"b\\c\u{e9}"))->get('/api/v1/ping', fn () => 'pong');

    $this->get('/api/v1/ping')->assertHeader('RateLimit-Policy', '"a\"b\\\\c";q=2;w=60');
});

it('leaves redirects without the fields', function (): void {
    RateLimiter::for('api', fn () => Limit::perMinute(5));
    Route::middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('api'))->get('/api/v1/moved', fn () => redirect('/api/v1/ping'));

    $this->get('/api/v1/moved')->assertRedirect()
        ->assertHeader('X-RateLimit-Remaining', '4')
        ->assertHeaderMissing('RateLimit');
});

it('leaves a throttling answer thrown further down the stack untouched', function (Throwable $thrownDownstream): void {
    RateLimiter::for('api', fn () => Limit::perMinute(5)->by('client'));
    $middleware = app(ThrottleRequestsWithRateLimitHeadersMiddleware::class);

    try {
        $middleware->handle(Request::create('/api/v1/ping'), fn () => throw $thrownDownstream, 'api');
        $this->fail('The downstream exception must propagate.');
    } catch (Throwable $caught) {
        expect($caught)->toBe($thrownDownstream);
        $headers = $caught instanceof HttpResponseException ? $caught->getResponse()->headers->all() : $caught->getHeaders();
        expect($headers)->not->toHaveKey('ratelimit')->not->toHaveKey('RateLimit');
    }
})->with([
    'another limiter 429' => fn () => new ThrottleRequestsException('Too Many Attempts.'),
    'a response exception' => fn () => new HttpResponseException(response('teapot', 418)),
]);

it('lets a limiter store failure through unchanged', function (): void {
    $limiter = new class(new Repository(new ArrayStore)) extends CacheRateLimiter
    {
        public function tooManyAttempts($key, $maxAttempts)
        {
            throw new RuntimeException('limiter store down');
        }
    };
    $limiter->for('api', fn () => Limit::perMinute(5)->by('client'));
    $middleware = new ThrottleRequestsWithRateLimitHeadersMiddleware($limiter);

    $middleware->handle(Request::create('/api/v1/ping'), fn () => response('pong'), 'api');
})->throws(RuntimeException::class, 'limiter store down');
