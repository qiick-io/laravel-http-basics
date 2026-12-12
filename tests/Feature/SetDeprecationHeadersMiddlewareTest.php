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
]);

it('rejects a hand-written middleware string with a malformed date', function (): void {
    Route::middleware(SetDeprecationHeadersMiddleware::class.':2026-11-21')->get('/api/v1/bad', fn () => 'ok');

    $this->withoutExceptionHandling()->get('/api/v1/bad');
})->throws(InvalidArgumentException::class, 'Unix seconds');
