<?php

declare(strict_types=1);

use Qiick\HttpBasics\Http\VaryHeaderMerger;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

it('adds a Vary token while preserving existing variants', function (array $varyLines, string $token, string $expected): void {
    $headers = new ResponseHeaderBag(['Vary' => $varyLines]);

    VaryHeaderMerger::add($headers, $token);

    expect($headers->all('Vary'))->toBe([$expected]);
})->with([
    'no existing value' => [[], 'Accept-Language', 'Accept-Language'],
    'multiple lines and empty items' => [['Accept-Encoding, ', 'Cookie, Origin'], 'Accept-Language', 'Accept-Encoding, Cookie, Origin, Accept-Language'],
    'case-insensitive duplicates' => [['Cookie, Accept-Language', 'cookie, accept-language'], 'Accept-Language', 'cookie, accept-language'],
    'padded new token' => [['Cookie'], ' Origin ', 'Cookie, Origin'],
    'padded duplicate token' => [['Cookie, Origin'], ' Origin ', 'Cookie, Origin'],
]);

it('leaves Vary untouched when the token is blank', function (string $token): void {
    $varyLines = ['Accept-Encoding', 'Cookie'];
    $headers = new ResponseHeaderBag(['Vary' => $varyLines]);
    $emptyHeaders = new ResponseHeaderBag;

    VaryHeaderMerger::add($headers, $token);
    VaryHeaderMerger::add($emptyHeaders, $token);

    expect($headers->all('Vary'))->toBe($varyLines)
        ->and($emptyHeaders->has('Vary'))->toBeFalse();
})->with([
    'empty' => '',
    'whitespace only' => " \t ",
]);
