<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Http;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Symfony\Component\HttpFoundation\Response;

/**
 * @api Builds an RFC 8288 `Link` header (rel `first`, `prev`, `next`, `last`) from a
 * Laravel paginator, so API clients can walk a list without parsing the JSON body.
 * The body keeps its `links` / `meta` keys; the header mirrors the same URLs.
 *
 * Which relations appear follows what the paginator knows: a length-aware paginator
 * has all four, a simple paginator has no `last`, a cursor paginator only `prev` and
 * `next`. A relation without a page (no `next` on the last page) is left out. The
 * URLs carry the query string only when the product calls `withQueryString()` or
 * `appends()` on the paginator, as for the body links.
 */
final class PaginationLinkHeaderBuilder
{
    /**
     * Returns the header value, or null when the paginator has no page to link to.
     *
     * @param  Paginator<array-key, mixed>|CursorPaginator<array-key, mixed>  $paginator
     */
    public static function build(Paginator|CursorPaginator $paginator): ?string
    {
        $targetsByRelation = $paginator instanceof Paginator
            ? [
                'first' => $paginator->url(1),
                'prev' => $paginator->previousPageUrl(),
                'next' => $paginator->nextPageUrl(),
                'last' => $paginator instanceof LengthAwarePaginator ? $paginator->url($paginator->lastPage()) : null,
            ]
            : [
                'prev' => $paginator->previousPageUrl(),
                'next' => $paginator->nextPageUrl(),
            ];

        $linkValues = [];

        foreach ($targetsByRelation as $relation => $target) {
            if ($target !== null) {
                $linkValues[] = '<'.self::escapeTarget($target).'>; rel="'.$relation.'"';
            }
        }

        return $linkValues === [] ? null : implode(', ', $linkValues);
    }

    /**
     * Appends the header to the response, keeping any `Link` already there (a
     * deprecation link, say). Leaves the response untouched when there is nothing to link.
     *
     * @param  Paginator<array-key, mixed>|CursorPaginator<array-key, mixed>  $paginator
     */
    public static function addTo(Response $response, Paginator|CursorPaginator $paginator): Response
    {
        $headerValue = self::build($paginator);

        if ($headerValue !== null) {
            $response->headers->set('Link', $headerValue, false);
        }

        return $response;
    }

    /**
     * The target sits inside `<…>` (RFC 8288 §3). The paginator URL embeds the
     * request path, so a `>`, a quote, a space or a control character must not end
     * the reference early or split the header: they are percent-encoded.
     */
    private static function escapeTarget(string $target): string
    {
        $unsafeCharacters = [...array_map(chr(...), range(0x00, 0x20)), "\x7F", '<', '>', '"'];

        return str_replace($unsafeCharacters, array_map(rawurlencode(...), $unsafeCharacters), $target);
    }
}
