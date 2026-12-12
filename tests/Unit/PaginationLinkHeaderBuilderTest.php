<?php

declare(strict_types=1);

use Illuminate\Http\Response;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Qiick\HttpBasics\Http\PaginationLinkHeaderBuilder;

const PAGINATION_TEST_PATH = 'https://api.example.test/api/v1/users';

it('links first, prev, next and last for a length-aware paginator', function (): void {
    $paginator = new LengthAwarePaginator(range(1, 10), 50, 10, 3, ['path' => PAGINATION_TEST_PATH]);

    expect(PaginationLinkHeaderBuilder::build($paginator))->toBe(
        '<https://api.example.test/api/v1/users?page=1>; rel="first", '
        .'<https://api.example.test/api/v1/users?page=2>; rel="prev", '
        .'<https://api.example.test/api/v1/users?page=4>; rel="next", '
        .'<https://api.example.test/api/v1/users?page=5>; rel="last"'
    );
});

it('leaves out prev on the first page and next on the last', function (): void {
    $firstPage = new LengthAwarePaginator(range(1, 10), 10, 10, 1, ['path' => PAGINATION_TEST_PATH]);

    expect(PaginationLinkHeaderBuilder::build($firstPage))->toBe(
        '<https://api.example.test/api/v1/users?page=1>; rel="first", '
        .'<https://api.example.test/api/v1/users?page=1>; rel="last"'
    );
});

it('links an empty list to its first page only', function (): void {
    $emptyList = new LengthAwarePaginator([], 0, 10, 1, ['path' => PAGINATION_TEST_PATH]);

    expect(PaginationLinkHeaderBuilder::build($emptyList))->toBe(
        '<https://api.example.test/api/v1/users?page=1>; rel="first", '
        .'<https://api.example.test/api/v1/users?page=1>; rel="last"'
    );
});

it('has no last link for a simple paginator', function (): void {
    $paginator = new Paginator(range(1, 11), 10, 2, ['path' => PAGINATION_TEST_PATH]);

    expect(PaginationLinkHeaderBuilder::build($paginator))->toBe(
        '<https://api.example.test/api/v1/users?page=1>; rel="first", '
        .'<https://api.example.test/api/v1/users?page=1>; rel="prev", '
        .'<https://api.example.test/api/v1/users?page=3>; rel="next"'
    );
});

it('links only prev and next for a cursor paginator, and nothing on a single page', function (): void {
    $items = collect([['id' => 1], ['id' => 2], ['id' => 3]]);
    $paginator = new CursorPaginator($items, 2, new Cursor(['id' => 0]), ['path' => PAGINATION_TEST_PATH, 'parameters' => ['id']]);
    $singlePage = new CursorPaginator(collect([['id' => 1]]), 2, null, ['path' => PAGINATION_TEST_PATH, 'parameters' => ['id']]);

    expect(PaginationLinkHeaderBuilder::build($paginator))
        ->toMatch('#^<https://api\.example\.test/api/v1/users\?cursor=[\w-]+>; rel="prev", <https://api\.example\.test/api/v1/users\?cursor=[\w-]+>; rel="next"$#')
        ->and(PaginationLinkHeaderBuilder::build($singlePage))->toBeNull();
});

it('keeps the query string the product appends', function (): void {
    $paginator = (new LengthAwarePaginator(range(1, 10), 20, 10, 1, ['path' => PAGINATION_TEST_PATH]))->appends(['sort' => 'name']);

    expect(PaginationLinkHeaderBuilder::build($paginator))->toContain('<https://api.example.test/api/v1/users?sort=name&page=2>; rel="next"');
});

it('percent-encodes characters that would end the link target or split the header', function (): void {
    $paginator = new LengthAwarePaginator([], 0, 10, 1, ['path' => "https://api.example.test/a>; rel=\"x\"\r\nSet-Cookie:\tb\x00\x7F<!~\xFF"]);

    expect(PaginationLinkHeaderBuilder::build($paginator))
        ->toStartWith("<https://api.example.test/a%3E;%20rel=%22x%22%0D%0ASet-Cookie:%09b%00%7F%3C!~\xFF?page=1>; rel=\"first\"");
});

it('appends to a Link header the response already has, and adds nothing without links', function (): void {
    $response = new Response('', 200, ['Link' => '<https://docs.example.test/upgrade>; rel="deprecation"']);
    $paginator = new LengthAwarePaginator(range(1, 10), 20, 10, 1, ['path' => PAGINATION_TEST_PATH]);
    $emptyCursor = new CursorPaginator(collect(), 2, null, ['path' => PAGINATION_TEST_PATH]);

    PaginationLinkHeaderBuilder::addTo($response, $paginator);
    $untouched = PaginationLinkHeaderBuilder::addTo(new Response, $emptyCursor);

    expect($response->headers->all('link'))->toHaveCount(2)
        ->and($response->headers->all('link')[0])->toBe('<https://docs.example.test/upgrade>; rel="deprecation"')
        ->and($untouched->headers->has('Link'))->toBeFalse();
});
