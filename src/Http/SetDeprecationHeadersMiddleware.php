<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Http;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @api Marks a deprecated route on every response so clients learn about it before
 * it disappears: `Deprecation` (RFC 9745 §2, a Structured Field Date `@<unix>`),
 * an optional `Sunset` (RFC 8594 §3, an HTTP-date) and an optional
 * `Link: <url>; rel="deprecation"` (RFC 9745 §3) pointing at the migration guide.
 *
 * Opt-in per route: `Route::middleware(SetDeprecationHeadersMiddleware::using(...))`.
 * The parameters travel through Laravel's `Class:param,param` middleware string, so
 * the dates are Unix seconds and the documentation URL comes last (it may contain
 * commas). They are validated when the string is built and again per request,
 * because a malformed date would send clients a value they cannot parse.
 */
final class SetDeprecationHeadersMiddleware
{
    /**
     * Builds the middleware string for a route.
     *
     * @throws InvalidArgumentException when the sunset precedes the deprecation (RFC 9745 §4)
     *                                  or the documentation URL is not an absolute http(s) URL
     */
    public static function using(DateTimeInterface $deprecatedAt, ?DateTimeInterface $sunsetAt = null, ?string $documentationUrl = null): string
    {
        $parameters = [
            (string) $deprecatedAt->getTimestamp(),
            $sunsetAt === null ? '' : (string) $sunsetAt->getTimestamp(),
            $documentationUrl ?? '',
        ];

        self::validate(...$parameters);

        return self::class.':'.implode(',', $parameters);
    }

    /**
     * Adds the headers to the response whatever its status: a deprecated resource
     * stays deprecated on errors too (RFC 9745 §5: deprecation changes no behaviour).
     * The `Link` value is appended so a pagination or other `Link` survives.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $deprecatedAt, string $sunsetAt = '', string ...$documentationUrlParts): Response
    {
        $documentationUrl = implode(',', $documentationUrlParts);
        self::validate($deprecatedAt, $sunsetAt, $documentationUrl);

        $response = $next($request);

        $response->headers->set('Deprecation', '@'.$deprecatedAt);

        if ($sunsetAt !== '') {
            $response->headers->set('Sunset', self::httpDate((int) $sunsetAt));
        }

        if ($documentationUrl !== '') {
            $response->headers->set('Link', '<'.$documentationUrl.'>; rel="deprecation"', false);
        }

        return $response;
    }

    private static function validate(string $deprecatedAt, string $sunsetAt, string $documentationUrl): void
    {
        if (preg_match('/^-?\d+$/', $deprecatedAt) !== 1) {
            throw new InvalidArgumentException('The deprecation date must be Unix seconds.');
        }

        if ($sunsetAt !== '' && preg_match('/^-?\d+$/', $sunsetAt) !== 1) {
            throw new InvalidArgumentException('The sunset date must be Unix seconds.');
        }

        // Both are digit strings here, so PHP compares them as numbers.
        if ($sunsetAt !== '' && $sunsetAt < $deprecatedAt) {
            throw new InvalidArgumentException('The sunset must not be earlier than the deprecation (RFC 9745 §4).');
        }

        // The URL lands inside `<…>` of a header value: only a plain absolute http(s) URL fits.
        if ($documentationUrl !== '' && preg_match('#\Ahttps?://[^\s<>"]+\z#i', $documentationUrl) !== 1) {
            throw new InvalidArgumentException('The deprecation documentation link must be an absolute http(s) URL.');
        }
    }

    /**
     * IMF-fixdate, the HTTP-date form RFC 9110 §5.6.7 tells senders to generate.
     */
    private static function httpDate(int $timestamp): string
    {
        return (new DateTimeImmutable('@'.$timestamp))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('D, d M Y H:i:s').' GMT';
    }
}
