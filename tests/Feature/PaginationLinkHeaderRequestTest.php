<?php

declare(strict_types=1);

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use Qiick\HttpBasics\Http\PaginationLinkHeaderBuilder;

it('builds the Link header from the configured app URL, not the request host, with only allowed query parameters', function (): void {
    config()->set('app.url', 'https://api.example.test');
    Route::get('/api/v1/users', function () {
        $users = (new LengthAwarePaginator(range(1, 10), 30, 10, 1))->withPath(request()->url())->withQueryString();

        return PaginationLinkHeaderBuilder::addTo(response()->json($users), $users, (string) config('app.url'), ['sort']);
    });

    $response = $this->getJson('https://attacker.example.test/api/v1/users?sort=name&signature=abc123');

    expect($response->json('next_page_url'))->toContain('attacker.example.test')
        ->and($response->headers->get('Link'))->toBe(
            '<https://api.example.test/api/v1/users?sort=name&page=1>; rel="first", '
            .'<https://api.example.test/api/v1/users?sort=name&page=2>; rel="next", '
            .'<https://api.example.test/api/v1/users?sort=name&page=3>; rel="last"'
        );
});
