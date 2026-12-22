<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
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

it('uses the default policy when a reused throttle runs inside an unlimited named limiter', function (): void {
    RateLimiter::for('unlimited', fn () => Limit::none());
    $middleware = app(ThrottleRequestsWithRateLimitHeadersMiddleware::class);
    $request = Request::create('/api/v1/ping');
    $request->setUserResolver(fn () => new GenericUser(['id' => 1]));

    $response = $middleware->handle(
        $request,
        fn (Request $request) => $middleware->handle($request, fn () => response('pong'), 5),
        'unlimited',
    );

    expect($response->headers->get('RateLimit-Policy'))->toBe('"default";q=5;w=60');
});

it('keeps a named limiter response intact and resets the policy for the next request', function (): void {
    $limiterResponse = response('Paused', 503);
    RateLimiter::for('paused', fn () => $limiterResponse);
    $middleware = app(ThrottleRequestsWithRateLimitHeadersMiddleware::class);
    $request = Request::create('/api/v1/ping');
    $request->setUserResolver(fn () => new GenericUser(['id' => 1]));
    $next = fn () => response('pong');

    expect($middleware->handle($request, $next, 'paused'))->toBe($limiterResponse)
        ->and($limiterResponse->headers->has('RateLimit-Policy'))->toBeFalse()
        ->and($middleware->handle($request, $next, 5)->headers->get('RateLimit-Policy'))->toBe('"default";q=5;w=60');
});

it('reduces a limiter name to a Structured Field String that needs no escaping', function (): void {
    // A comma cannot travel through a route's middleware string, so the middleware is called directly.
    RateLimiter::for("a\"b\\c,d;e\u{e9}", fn () => Limit::perMinute(2));
    $middleware = app(ThrottleRequestsWithRateLimitHeadersMiddleware::class);

    $response = $middleware->handle(Request::create('/api/v1/ping'), fn () => response('pong'), "a\"b\\c,d;e\u{e9}");

    expect($response->headers->get('RateLimit-Policy'))->toBe('"abcde";q=2;w=60');
});

it('advertises only whole-second windows and representable quotas', function (): void {
    RateLimiter::for('huge', fn () => [Limit::perMinute(1_000_000_000_000_000)->by('a'), Limit::perMinute(999_999_999_999_999)->by('b')]);
    Route::middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::with(5, 0.125))->get('/api/v1/fraction', fn () => 'pong');
    Route::middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('huge'))->get('/api/v1/huge', fn () => 'pong');

    $this->get('/api/v1/fraction')
        ->assertHeader('X-RateLimit-Remaining', '4')
        ->assertHeader('RateLimit-Policy', '"default";q=5')
        ->assertHeader('RateLimit', '"default";a=4;w=7');
    $this->get('/api/v1/huge')->assertOk()
        ->assertHeader('RateLimit-Policy', '"huge-2";q=999999999999999;w=60')
        ->assertHeader('RateLimit', '"huge-2";a=999999999999998;w=60');
});

it('advertises a zero quota and nothing when no limit is representable', function (): void {
    RateLimiter::for('closed', fn () => Limit::perMinute(0));
    RateLimiter::for('negative', fn () => new Limit('', -1, 60));
    Route::middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('closed'))->get('/api/v1/closed', fn () => 'pong');
    Route::middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('negative'))->get('/api/v1/negative', fn () => 'pong');

    $this->get('/api/v1/closed')->assertHeader('RateLimit-Policy', '"closed";q=0;w=60')->assertHeader('RateLimit', '"closed";a=0;w=60');
    $this->get('/api/v1/negative')->assertOk()->assertHeader('X-RateLimit-Limit', '-1')->assertHeaderMissing('RateLimit-Policy')->assertHeaderMissing('RateLimit');
});

it('keeps the inner policy when throttles are nested, on success and on the inner 429', function (): void {
    RateLimiter::for('group', fn () => Limit::perMinute(100));
    RateLimiter::for('route', fn () => Limit::perMinute(1));
    Route::middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('group'))->group(function (): void {
        Route::middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('route'))->get('/api/v1/upload', fn () => 'ok');
    });
    Route::middleware([ThrottleRequestsWithRateLimitHeadersMiddleware::with(10, 1), ThrottleRequestsWithRateLimitHeadersMiddleware::with(20, 1)])
        ->get('/api/v1/twice', fn () => 'ok');

    $this->get('/api/v1/upload')
        ->assertOk()
        ->assertHeader('RateLimit-Policy', '"route";q=1;w=60, "group";q=100;w=60')
        ->assertHeader('RateLimit', '"route";a=0;w=60, "group";a=99;w=60');
    $this->get('/api/v1/upload')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After', '60')
        ->assertHeader('RateLimit-Policy', '"route";q=1;w=60, "group";q=100;w=60')
        ->assertHeader('RateLimit', '"route";a=0;w=60, "group";a=98;w=60');
    // Identifiers compare case-insensitively (draft §2.1); the outer limiter takes the next free suffix.
    RateLimiter::for('api', fn () => Limit::perMinute(50));
    RateLimiter::for('API', fn () => [Limit::perMinute(60), Limit::perHour(600)]);
    RateLimiter::for('MULTI', fn () => [Limit::perMinute(70), Limit::perHour(700)]);
    RateLimiter::for('multi', fn () => Limit::perMinute(80));
    Route::middleware([ThrottleRequestsWithRateLimitHeadersMiddleware::using('API'), ThrottleRequestsWithRateLimitHeadersMiddleware::using('api')])
        ->get('/api/v1/cased', fn () => 'ok');
    Route::middleware([ThrottleRequestsWithRateLimitHeadersMiddleware::using('multi'), ThrottleRequestsWithRateLimitHeadersMiddleware::using('MULTI')])
        ->get('/api/v1/suffixed', fn () => 'ok');

    $this->get('/api/v1/cased')->assertHeader('RateLimit-Policy', '"api";q=50;w=60, "API-2";q=60;w=60, "API-2-2";q=600;w=3600');
    $this->get('/api/v1/suffixed')->assertHeader('RateLimit-Policy', '"MULTI";q=70;w=60, "MULTI-2";q=700;w=3600, "multi-3";q=80;w=60');
    $this->get('/api/v1/twice')->assertHeader('RateLimit-Policy', '"default";q=20;w=60, "default-2";q=10;w=60');
});

it('keeps the successful response and omits the fields when the metadata cannot be read', function (): void {
    $limiter = new class(new Repository(new ArrayStore)) extends CacheRateLimiter
    {
        public function availableIn($key)
        {
            throw new RuntimeException('limiter store down');
        }
    };
    $limiter->for('api', fn () => Limit::perMinute(5)->by('client'));
    $middleware = new ThrottleRequestsWithRateLimitHeadersMiddleware($limiter);

    $response = $middleware->handle(Request::create('/api/v1/ping'), fn () => response('pong'), 'api');

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('X-RateLimit-Remaining'))->toBe('4')
        ->and($response->headers->has('RateLimit'))->toBeFalse()
        ->and($response->headers->has('RateLimit-Policy'))->toBeFalse();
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
