<?php

declare(strict_types=1);

use Qiick\HttpBasics\Http\VaryHeader;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

it('adds a VaryHeader token while preserving existing variants', function (array $varyLines, string $expected): void {
    $headers = new ResponseHeaderBag(['Vary' => $varyLines]);

    VaryHeader::add($headers, 'Accept-Language');

    expect($headers->all('Vary'))->toBe([$expected]);
})->with([
    'no existing value' => [[], 'Accept-Language'],
    'multiple lines and empty items' => [['Accept-Encoding, ', 'Cookie, Origin'], 'Accept-Encoding, Cookie, Origin, Accept-Language'],
    'case-insensitive duplicates' => [['Cookie, Accept-Language', 'cookie, accept-language'], 'cookie, accept-language'],
]);
