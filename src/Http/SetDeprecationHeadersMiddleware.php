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
    /** 9999-12-31 23:59:59 UTC. */
    private const int LAST_FOUR_DIGIT_YEAR_SECOND = 253402300799;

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
        // A Structured Field Date is an Integer of at most 15 digits (RFC 9651 §3.3.1, §3.3.7).
        if (preg_match('/\A(?:0|-?[1-9]\d{0,14})\z/', $deprecatedAt) !== 1) {
            throw new InvalidArgumentException('The deprecation date must be Unix seconds.');
        }

        // An IMF-fixdate has a four-digit year (RFC 9110 §5.6.7): 1970 up to the end of 9999.
        if ($sunsetAt !== '' && (preg_match('/\A(?:0|[1-9]\d{0,11})\z/', $sunsetAt) !== 1 || $sunsetAt > self::LAST_FOUR_DIGIT_YEAR_SECOND)) {
            throw new InvalidArgumentException('The sunset date must be Unix seconds between 1970 and the end of 9999.');
        }

        // Both are digit strings here, so PHP compares them as numbers.
        if ($sunsetAt !== '' && $sunsetAt < $deprecatedAt) {
            throw new InvalidArgumentException('The sunset must not be earlier than the deprecation (RFC 9745 §4).');
        }

        if ($documentationUrl !== '' && ! self::isDocumentationUrl($documentationUrl)) {
            throw new InvalidArgumentException('The deprecation documentation link must be an absolute http(s) URL.');
        }
    }

    private static function isDocumentationUrl(string $url): bool
    {
        // The URL goes inside `<…>` and may only contain URI characters.
        if (preg_match('#\Ahttps?://[^\x00-\x20\x7F-\xFF<>"\\\\^`{|}]+\z#i', $url) !== 1
            || preg_match('/%(?![0-9A-Fa-f]{2})/', $url) === 1) {
            return false;
        }

        // PHP's URL filter rejects underscores in host labels used by existing installations.
        $urlForValidation = preg_replace_callback(
            '#\Ahttps?://[^/?\#]+#i',
            static fn (array $authority): string => str_replace('_', 'a', $authority[0]),
            $url,
        );

        if ($urlForValidation === null) {
            return false;
        }

        return filter_var($urlForValidation, FILTER_VALIDATE_URL) !== false
            && parse_url($urlForValidation, PHP_URL_PORT) !== 0;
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
