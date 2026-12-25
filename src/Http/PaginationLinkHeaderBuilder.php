<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Http;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Pagination\AbstractCursorPaginator;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @api Builds an RFC 8288 `Link` header (rel `first`, `prev`, `next`, `last`) from a
 * Laravel paginator, so API clients can walk a list without parsing the JSON body.
 * The body keeps its `links` / `meta` keys; the header mirrors the same pages.
 *
 * Which relations appear follows what the paginator knows: a length-aware paginator
 * has all four, a simple paginator has no `last`, a cursor paginator only `prev` and
 * `next`. A relation without a page (no `next` on the last page) is left out.
 *
 * Laravel builds paginator URLs from the request's own host and, with
 * `withQueryString()`, from every incoming query parameter. Neither belongs in a
 * header clients follow: a spoofed `Host` would point them elsewhere, and a signature
 * or token in the query would be echoed. So each target is rebuilt from the
 * product's trusted origin (`config('app.url')`), the paginator's path, the page or
 * cursor parameter and only the query parameters the product allows.
 */
final class PaginationLinkHeaderBuilder
{
    /**
     * Returns the header value, or null when the paginator has no page to link to.
     *
     * @param  (Paginator<array-key, mixed>&AbstractPaginator<array-key, mixed>)|(CursorPaginator<array-key, mixed>&AbstractCursorPaginator<array-key, mixed>)  $paginator
     * @param  string  $trustedOrigin  the app's canonical URL; only its scheme, host and port are used
     * @param  list<string>  $allowedQueryParameters  top-level query keys kept besides the page or cursor (`sort`, `filter`)
     *
     * @throws InvalidArgumentException when the trusted origin is not an absolute http(s) URL
     *                                  or the paginator path cannot be parsed
     */
    public static function build(
        (Paginator&AbstractPaginator)|(CursorPaginator&AbstractCursorPaginator) $paginator,
        string $trustedOrigin,
        array $allowedQueryParameters = [],
    ): ?string {
        $origin = self::origin($trustedOrigin);

        if ($paginator instanceof AbstractPaginator) {
            $positionParameter = $paginator->getPageName();
            $targetsByRelation = [
                'first' => $paginator->url(1),
                'prev' => $paginator->previousPageUrl(),
                'next' => $paginator->nextPageUrl(),
                'last' => $paginator instanceof LengthAwarePaginator ? $paginator->url($paginator->lastPage()) : null,
            ];
        } else {
            $positionParameter = $paginator->getCursorName();
            $targetsByRelation = [
                'prev' => $paginator->previousPageUrl(),
                'next' => $paginator->nextPageUrl(),
            ];
        }

        $linkValues = [];

        foreach ($targetsByRelation as $relation => $target) {
            if ($target !== null) {
                $linkValues[] = '<'.self::trustedTarget($target, $origin, $positionParameter, $allowedQueryParameters).'>; rel="'.$relation.'"';
            }
        }

        return $linkValues === [] ? null : implode(', ', $linkValues);
    }

    /**
     * Appends the header to the response, keeping any `Link` already there (a
     * deprecation link, say). Leaves the response untouched when there is nothing to link.
     *
     * @param  (Paginator<array-key, mixed>&AbstractPaginator<array-key, mixed>)|(CursorPaginator<array-key, mixed>&AbstractCursorPaginator<array-key, mixed>)  $paginator
     * @param  list<string>  $allowedQueryParameters
     *
     * @throws InvalidArgumentException when the trusted origin is not an absolute http(s) URL
     */
    public static function addTo(
        Response $response,
        (Paginator&AbstractPaginator)|(CursorPaginator&AbstractCursorPaginator) $paginator,
        string $trustedOrigin,
        array $allowedQueryParameters = [],
    ): Response {
        $headerValue = self::build($paginator, $trustedOrigin, $allowedQueryParameters);

        if ($headerValue !== null) {
            $response->headers->set('Link', $headerValue, false);
        }

        return $response;
    }

    private static function origin(string $trustedOrigin): string
    {
        $message = "The trusted origin must be an absolute http(s) URL, such as config('app.url').";

        // Bracketed IPv6 is a host too; parse_url keeps the brackets, and DNS names stay ASCII.
        if (preg_match('#\A(https?)://(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9.-]+)(?::(\d{1,5}))?(?:[/?\#]|\z)#i', $trustedOrigin, $originMatch) !== 1) {
            throw new InvalidArgumentException($message);
        }

        $host = strtolower($originMatch[2]);

        if (str_starts_with($host, '[')) {
            $ipv6 = substr($host, 1, -1);

            // filter_var returns the address string, not true; keep that exact slice so a short substr cannot pass as another address.
            if (! is_string(filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) || '['.$ipv6.']' !== $host) {
                throw new InvalidArgumentException($message);
            }
        }

        $port = $originMatch[3] ?? '';

        if ($port !== '' && ((int) $port < 1 || (int) $port > 65535)) {
            throw new InvalidArgumentException($message);
        }

        return strtolower($originMatch[1]).'://'.$host.($port !== '' ? ':'.$port : '');
    }

    /**
     * The paginator always puts its page or cursor in the query, so the query is never empty.
     *
     * @param  list<string>  $allowedQueryParameters
     */
    private static function trustedTarget(string $paginatorUrl, string $origin, string $positionParameter, array $allowedQueryParameters): string
    {
        $targetParts = self::urlParts($paginatorUrl);
        parse_str($targetParts['query'] ?? '', $queryParameters);
        $keptParameters = array_intersect_key($queryParameters, array_flip($allowedQueryParameters));

        // `page[number]` arrives as a nested key. Its siblings, such as `page[size]`, still need the allowlist.
        $positionPath = str_replace(['[', ']'], ['.', ''], $positionParameter);
        Arr::set($keptParameters, $positionPath, Arr::get($queryParameters, $positionPath));

        return $origin
            .self::escapePath('/'.ltrim($targetParts['path'] ?? '', '/'))
            .'?'.http_build_query($keptParameters, encoding_type: PHP_QUERY_RFC3986);
    }

    /**
     * @return array{path?: string, query?: string}
     *
     * @throws InvalidArgumentException when the URL cannot be parsed
     */
    private static function urlParts(string $url): array
    {
        $parts = parse_url($url);

        if ($parts === false) {
            throw new InvalidArgumentException('The pagination link URL cannot be parsed.');
        }

        return $parts;
    }

    /**
     * The target must be a URI reference inside `<…>` (RFC 8288 §3.1): controls, space,
     * DEL, the characters RFC 3986 §2 leaves out of URIs and non-ASCII bytes (an IRI
     * path) are percent-encoded, so nothing can end the reference early or split the header.
     */
    private static function escapePath(string $path): string
    {
        return (string) preg_replace_callback(
            '/[^\x21-\x7E]|[<>"\\\\^`{|}]/',
            static fn (array $match): string => rawurlencode($match[0]),
            $path,
        );
    }
}
