<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Qiick\HttpBasics\Http\SetDeprecationHeadersMiddleware;

// 1795132800 is 2026-11-20 00:00:00 UTC, 1826668800 one year later.

it('sends Deprecation, Sunset and a deprecation Link on the route', function (): void {
    Route::middleware(SetDeprecationHeadersMiddleware::using(
        new DateTimeImmutable('@1795132800'),
        new DateTimeImmutable('@1826668800'),
        'https://docs.example.test/upgrade?from=v1,v2#users',
    ))->get('/api/v1/users', fn () => response()->json([]));

    $response = $this->getJson('/api/v1/users');

    $response->assertOk()
        ->assertHeader('Deprecation', '@1795132800')
        ->assertHeader('Sunset', 'Sat, 20 Nov 2027 00:00:00 GMT')
        ->assertHeader('Link', '<https://docs.example.test/upgrade?from=v1,v2#users>; rel="deprecation"');
});

it('sends only Deprecation when no sunset or link is given, also on errors', function (): void {
    Route::middleware(SetDeprecationHeadersMiddleware::using(new DateTimeImmutable('@1795132800')))
        ->get('/api/v1/gone', fn () => abort(404));

    $response = $this->getJson('/api/v1/gone');

    $response->assertNotFound()
        ->assertHeader('Deprecation', '@1795132800')
        ->assertHeaderMissing('Sunset')
        ->assertHeaderMissing('Link');
});

it('keeps a Link header the route already sent', function (): void {
    Route::middleware(SetDeprecationHeadersMiddleware::using(new DateTimeImmutable('@1795132800'), null, 'https://docs.example.test/upgrade'))
        ->get('/api/v1/items', fn () => response()->json([])->header('Link', '<https://api.example.test/items?page=2>; rel="next"'));

    $links = $this->getJson('/api/v1/items')->baseResponse->headers->all('link');

    expect($links)->toBe([
        '<https://api.example.test/items?page=2>; rel="next"',
        '<https://docs.example.test/upgrade>; rel="deprecation"',
    ]);
});

it('accepts a sunset at the deprecation instant and a hand-written string with only the date', function (): void {
    Route::middleware(SetDeprecationHeadersMiddleware::using(new DateTimeImmutable('@1795132800'), new DateTimeImmutable('@1795132800')))
        ->get('/api/v1/same', fn () => 'ok');
    Route::middleware(SetDeprecationHeadersMiddleware::class.':1795132800')->get('/api/v1/bare', fn () => 'ok');

    $this->get('/api/v1/same')->assertHeader('Sunset', 'Fri, 20 Nov 2026 00:00:00 GMT');
    $this->get('/api/v1/bare')->assertHeader('Deprecation', '@1795132800')->assertHeaderMissing('Sunset');
});

it('rejects a sunset earlier than the deprecation', function (): void {
    SetDeprecationHeadersMiddleware::using(new DateTimeImmutable('@1826668800'), new DateTimeImmutable('@1795132800'));
})->throws(InvalidArgumentException::class, 'RFC 9745');

it('rejects a documentation link that could break out of the header', function (string $documentationUrl): void {
    SetDeprecationHeadersMiddleware::using(new DateTimeImmutable('@1795132800'), null, $documentationUrl);
})->throws(InvalidArgumentException::class)->with([
    'relative' => ['/docs/upgrade'],
    'javascript scheme' => ['javascript:alert(1)'],
    'angle bracket' => ['https://docs.example.test/a>; rel="next"'],
    'line break' => ["https://docs.example.test/a\r\nSet-Cookie: x=1"],
    'trailing line break' => ["https://docs.example.test/a\n"],
    'control character' => ["https://docs.example.test/a\x01b"],
    'non-ASCII' => ["https://docs.example.test/\u{e9}"],
    'backslash' => ['https://docs.example.test\\@evil.test/'],
]);

it('rejects a hand-written middleware string with a malformed or unrepresentable date', function (string $parameters): void {
    Route::middleware(SetDeprecationHeadersMiddleware::class.':'.$parameters)->get('/api/v1/bad', fn () => 'ok');

    $this->withoutExceptionHandling()->get('/api/v1/bad');
})->throws(InvalidArgumentException::class, 'Unix seconds')->with([
    'ISO date' => ['2026-11-21'],
    'leading zero' => ['01795132800'],
    'sixteen digits' => ['1000000000000000'],
    'trailing line break' => ["1795132800\n"],
    'sunset after 9999' => ['1795132800,253402300800'],
    'negative sunset' => ['-10,-5'],
    'sunset trailing line break' => ["1795132800,1826668800\n"],
]);

it('rejects malformed absolute deprecation documentation URLs', function (string $documentationUrl): void {
    SetDeprecationHeadersMiddleware::using(new DateTimeImmutable('@1795132800'), documentationUrl: $documentationUrl);
})->throws(InvalidArgumentException::class, 'absolute http(s) URL')->with([
    'missing authority' => ['https:///upgrade'],
    'port zero' => ['https://docs.example.test:0/upgrade'],
    'invalid port' => ['https://docs.example.test:65536/upgrade'],
    'incomplete percent escape' => ['https://docs.example.test/upgrade%2'],
]);

it('keeps a legacy underscore host in a deprecation link', function (): void {
    $documentationUrl = 'https://docs_internal.example.test:8443/guide_v2';
    Route::middleware(SetDeprecationHeadersMiddleware::using(new DateTimeImmutable('@1795132800'), documentationUrl: $documentationUrl))
        ->get('/api/v1/legacy-docs', fn () => 'ok');

    $this->get('/api/v1/legacy-docs')->assertHeader('Link', '<'.$documentationUrl.'>; rel="deprecation"');
});

it('accepts the widest representable dates', function (): void {
    Route::middleware(SetDeprecationHeadersMiddleware::class.':-999999999999999,253402300799')->get('/api/v1/edge', fn () => 'ok');

    $this->get('/api/v1/edge')
        ->assertHeader('Deprecation', '@-999999999999999')
        ->assertHeader('Sunset', 'Fri, 31 Dec 9999 23:59:59 GMT');
});
