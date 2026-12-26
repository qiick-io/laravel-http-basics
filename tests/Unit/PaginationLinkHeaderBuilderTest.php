<?php

declare(strict_types=1);

use Illuminate\Http\Response;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Qiick\HttpBasics\Http\PaginationLinkHeaderBuilder;

// The paginator path carries an untrusted host on purpose: the header must not.
const PAGINATION_TEST_PATH = 'https://spoofed.example.test/api/v1/users';
const PAGINATION_TEST_ORIGIN = 'https://api.example.test/ignored/path?x=1';

it('links first, prev, next and last for a length-aware paginator on the trusted origin', function (): void {
    $paginator = new LengthAwarePaginator(range(1, 10), 50, 10, 3, ['path' => PAGINATION_TEST_PATH]);

    expect(PaginationLinkHeaderBuilder::build($paginator, PAGINATION_TEST_ORIGIN))->toBe(
        '<https://api.example.test/api/v1/users?page=1>; rel="first", '
        .'<https://api.example.test/api/v1/users?page=2>; rel="prev", '
        .'<https://api.example.test/api/v1/users?page=4>; rel="next", '
        .'<https://api.example.test/api/v1/users?page=5>; rel="last"'
    );
});

it('leaves out prev on the first page and next on the last, and keeps the origin port', function (): void {
    $firstPage = new LengthAwarePaginator(range(1, 10), 10, 10, 1, ['path' => PAGINATION_TEST_PATH]);

    expect(PaginationLinkHeaderBuilder::build($firstPage, 'HTTP://localhost:8080'))->toBe(
        '<http://localhost:8080/api/v1/users?page=1>; rel="first", '
        .'<http://localhost:8080/api/v1/users?page=1>; rel="last"'
    );
});

it('has no last link for a simple paginator and honours a custom page name', function (): void {
    $paginator = new Paginator(range(1, 11), 10, 2, ['path' => PAGINATION_TEST_PATH, 'pageName' => 'p']);

    expect(PaginationLinkHeaderBuilder::build($paginator, PAGINATION_TEST_ORIGIN))->toBe(
        '<https://api.example.test/api/v1/users?p=1>; rel="first", '
        .'<https://api.example.test/api/v1/users?p=1>; rel="prev", '
        .'<https://api.example.test/api/v1/users?p=3>; rel="next"'
    );
});

it('links only prev and next for a cursor paginator, and nothing on a single page', function (): void {
    $items = collect([['id' => 1], ['id' => 2], ['id' => 3]]);
    $paginator = new CursorPaginator($items, 2, new Cursor(['id' => 0]), ['path' => PAGINATION_TEST_PATH, 'parameters' => ['id']]);
    $singlePage = new CursorPaginator(collect([['id' => 1]]), 2, null, ['path' => PAGINATION_TEST_PATH, 'parameters' => ['id']]);

    $paginator->appends(['sort' => 'name', 'token' => 'secret']);

    expect(PaginationLinkHeaderBuilder::build($paginator, PAGINATION_TEST_ORIGIN, ['sort']))
        ->toMatch('#^<https://api\.example\.test/api/v1/users\?sort=name&cursor=[\w-]+>; rel="prev", <https://api\.example\.test/api/v1/users\?sort=name&cursor=[\w-]+>; rel="next"$#')
        ->and(PaginationLinkHeaderBuilder::build($singlePage, PAGINATION_TEST_ORIGIN))->toBeNull();
});

it('links a nested page name such as page[number] without its siblings', function (): void {
    $paginator = (new LengthAwarePaginator(range(1, 10), 95, 10, 3, ['path' => PAGINATION_TEST_PATH, 'pageName' => 'page[number]']))
        ->appends(['page' => ['size' => '10', 'number' => '3']]);

    expect(PaginationLinkHeaderBuilder::build($paginator, PAGINATION_TEST_ORIGIN))->toBe(
        '<https://api.example.test/api/v1/users?page%5Bnumber%5D=1>; rel="first", '
        .'<https://api.example.test/api/v1/users?page%5Bnumber%5D=2>; rel="prev", '
        .'<https://api.example.test/api/v1/users?page%5Bnumber%5D=4>; rel="next", '
        .'<https://api.example.test/api/v1/users?page%5Bnumber%5D=10>; rel="last"'
    )
        ->and(PaginationLinkHeaderBuilder::build($paginator, PAGINATION_TEST_ORIGIN, ['page']))
        ->toContain('<https://api.example.test/api/v1/users?page%5Bsize%5D=10&page%5Bnumber%5D=4>; rel="next"');
});

it('links a nested cursor name', function (): void {
    $items = collect([['id' => 1], ['id' => 2], ['id' => 3]]);
    $paginator = new CursorPaginator($items, 2, null, ['path' => PAGINATION_TEST_PATH, 'parameters' => ['id'], 'cursorName' => 'page[after]']);

    expect(PaginationLinkHeaderBuilder::build($paginator, PAGINATION_TEST_ORIGIN))
        ->toMatch('#^<https://api\.example\.test/api/v1/users\?page%5Bafter%5D=[\w-]+>; rel="next"$#');
});

it('keeps only the allowed query parameters', function (): void {
    $paginator = (new LengthAwarePaginator(range(1, 10), 20, 10, 1, ['path' => PAGINATION_TEST_PATH]))
        ->appends(['sort' => 'name', 'filter' => ['status' => 'active'], 'signature' => 'secret', 'token' => 'secret']);

    expect(PaginationLinkHeaderBuilder::build($paginator, PAGINATION_TEST_ORIGIN, ['sort', 'filter']))
        ->toContain('<https://api.example.test/api/v1/users?sort=name&filter%5Bstatus%5D=active&page=2>; rel="next"')
        ->not->toContain('secret');
});

it('percent-encodes characters and non-ASCII bytes that are not allowed in a URI reference', function (): void {
    $paginator = new LengthAwarePaginator([], 0, 10, 1, ['path' => "https://spoofed.example.test/a>; rel=\"x\"\r\nb\x7F<!~\\^`{|}\u{e9}\xFF"]);
    $escapedPath = '/a%3E;%20rel=%22x%22__b_%3C!~%5C%5E%60%7B%7C%7D%C3%A9%FF';

    expect(PaginationLinkHeaderBuilder::build($paginator, PAGINATION_TEST_ORIGIN))
        ->toBe("<https://api.example.test{$escapedPath}?page=1>; rel=\"first\", <https://api.example.test{$escapedPath}?page=1>; rel=\"last\"");
});

it('links the root path when the paginator path has none', function (): void {
    $paginator = new LengthAwarePaginator([], 0, 10, 1, ['path' => 'https://spoofed.example.test']);

    expect(PaginationLinkHeaderBuilder::build($paginator, PAGINATION_TEST_ORIGIN))->toStartWith('<https://api.example.test/?page=1>; rel="first"');
});

it('refuses a paginator path it cannot parse', function (): void {
    PaginationLinkHeaderBuilder::build(new LengthAwarePaginator([], 0, 10, 1, ['path' => 'http:///broken']), PAGINATION_TEST_ORIGIN);
})->throws(InvalidArgumentException::class, 'cannot be parsed');

it('accepts a bracketed IPv6 trusted origin and keeps its port', function (): void {
    $paginator = new LengthAwarePaginator(range(1, 10), 20, 10, 1, ['path' => PAGINATION_TEST_PATH]);

    expect(PaginationLinkHeaderBuilder::build($paginator, 'HTTP://[::1]:8000'))
        ->toStartWith('<http://[::1]:8000/api/v1/users?page=1>; rel="first"')
        ->and(PaginationLinkHeaderBuilder::build($paginator, 'http://[2001:db8::1]'))
        ->toStartWith('<http://[2001:db8::1]/api/v1/users?page=1>; rel="first"');
});

it('lower-cases a DNS trusted origin and keeps ports 1 and 65535', function (): void {
    $paginator = new LengthAwarePaginator(range(1, 10), 20, 10, 1, ['path' => PAGINATION_TEST_PATH]);

    expect(PaginationLinkHeaderBuilder::build($paginator, 'HTTPS://API.EXAMPLE.TEST:1'))
        ->toStartWith('<https://api.example.test:1/api/v1/users?page=1>; rel="first"')
        ->and(PaginationLinkHeaderBuilder::build($paginator, 'https://api.example.test:65535'))
        ->toStartWith('<https://api.example.test:65535/api/v1/users?page=1>; rel="first"');
});

it('rejects a trusted origin that is not an absolute http(s) URL', function (string $trustedOrigin): void {
    PaginationLinkHeaderBuilder::build(new LengthAwarePaginator([], 0, 10, 1), $trustedOrigin);
})->throws(InvalidArgumentException::class)->with([
    'empty' => [''],
    'relative' => ['/api'],
    'other scheme' => ['ftp://api.example.test'],
    'host with a header break' => ["https://api.example.test\r\nX: y"],
    'unparseable' => ['https:///api'],
    'userinfo' => ['https://user:pass@api.example.test'],
    'invalid ipv6' => ['http://[not-an-ip]'],
    'bracketed address that is not ipv6' => ['http://[1.2.3.4]'],
    'ipv6 missing bracket' => ['http://[::1'],
    'port zero' => ['https://api.example.test:0'],
    'port too large' => ['https://api.example.test:65536'],
]);

it('appends to a Link header the response already has, and adds nothing without links', function (): void {
    $response = new Response('', 200, ['Link' => '<https://docs.example.test/upgrade>; rel="deprecation"']);
    $paginator = new LengthAwarePaginator(range(1, 10), 20, 10, 1, ['path' => PAGINATION_TEST_PATH]);
    $emptyCursor = new CursorPaginator(collect(), 2, null, ['path' => PAGINATION_TEST_PATH]);

    PaginationLinkHeaderBuilder::addTo($response, $paginator, PAGINATION_TEST_ORIGIN);
    $untouched = PaginationLinkHeaderBuilder::addTo(new Response, $emptyCursor, PAGINATION_TEST_ORIGIN);

    expect($response->headers->all('link'))->toBe([
        '<https://docs.example.test/upgrade>; rel="deprecation"',
        '<https://api.example.test/api/v1/users?page=1>; rel="first", <https://api.example.test/api/v1/users?page=2>; rel="next", <https://api.example.test/api/v1/users?page=2>; rel="last"',
    ])->and($untouched->headers->has('Link'))->toBeFalse();
});
