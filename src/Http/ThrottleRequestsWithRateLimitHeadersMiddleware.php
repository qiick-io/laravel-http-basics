<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Http;

use Closure;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * @api Laravel's `throttle` middleware plus the IETF `RateLimit-Policy` and
 * `RateLimit` fields (draft-ietf-httpapi-ratelimit-headers-12 §2 and §3), so clients
 * can pace themselves before they hit a 429.
 *
 * Laravel still adds `X-RateLimit-Limit`, `X-RateLimit-Remaining` and, on a 429,
 * `Retry-After` and `X-RateLimit-Reset`. The `X-RateLimit-*` fields are deprecated:
 * they stay for one minor release so clients can switch, `Retry-After` stays for good.
 *
 * Opt-in: products alias it as `throttle` or use it in place of `ThrottleRequests`
 * on their API routes; limits, named limiters and keys work unchanged.
 *
 * Each Laravel limit becomes one policy. Its identifier is the named limiter (`api`),
 * suffixed `-2`, `-3`, … when the limiter returns several limits, or `default` for
 * `throttle:60,1`. The limit's key (a user id or IP address) is never sent, and
 * neither is the draft's optional `pk` partition key (draft §10: it may identify
 * the client).
 */
final class ThrottleRequestsWithRateLimitHeadersMiddleware extends ThrottleRequests
{
    private const string UNNAMED_POLICY = 'default';

    /** RFC 9651 §3.3.1: at most 15 digits. */
    private const int STRUCTURED_INTEGER_MAX = 999_999_999_999_999;

    /**
     * Passed from Laravel's named limiter callback into `handleRequest()`,
     * where the name is consumed before downstream middleware can run.
     */
    private string $policyName = self::UNNAMED_POLICY;

    /**
     * @param  Request  $request
     * @param  string  $limiterName
     */
    protected function handleRequestUsingNamedLimiter($request, Closure $next, $limiterName, Closure $limiter)
    {
        try {
            return parent::handleRequestUsingNamedLimiter($request, $next, $limiterName, function (Request $request) use ($limiter, $limiterName): mixed {
                $limits = $limiter($request);

                // An unlimited limiter calls the next middleware without running handleRequest().
                if (! $limits instanceof Unlimited) {
                    $this->policyName = $limiterName;
                }

                return $limits;
            });
        } finally {
            $this->policyName = self::UNNAMED_POLICY;
        }
    }

    /**
     * Adds the fields to a passed response and to the 429 Laravel builds when a
     * limit is exhausted. An exception thrown further down the stack (after the
     * limiter let the request through) is left alone: it is not this limiter's answer.
     *
     * @param  Request  $request
     * @param  array<array-key, object{key: string, maxAttempts: int, decaySeconds: int|float}>  $limits
     */
    protected function handleRequest($request, Closure $next, array $limits)
    {
        $policyName = $this->policyName;
        $this->policyName = self::UNNAMED_POLICY;
        $hasReachedNext = false;

        try {
            $response = parent::handleRequest($request, function ($request) use ($next, &$hasReachedNext): mixed {
                $hasReachedNext = true;

                return $next($request);
            }, $limits);
        } catch (RuntimeException $exception) {
            // Only this limiter's own answers are decorated: ThrottleRequestsException, or
            // HttpResponseException when the exhausted limit has a response callback.
            if (! $hasReachedNext && $exception instanceof ThrottleRequestsException) {
                $exception->setHeaders($exception->getHeaders() + $this->rateLimitFields(new HeaderBag, $policyName, $limits));
            } elseif (! $hasReachedNext && $exception instanceof HttpResponseException) {
                $headers = $exception->getResponse()->headers;
                $headers->add($this->rateLimitFields($headers, $policyName, $limits));
            }

            throw $exception;
        }

        // Draft §5: servers should avoid the fields on redirects.
        if ($response instanceof Response && ! $response->isRedirection()) {
            $response->headers->add($this->rateLimitFields($response->headers, $policyName, $limits));
        }

        return $response;
    }

    /**
     * The fields to set: items already on the response (an inner `throttle` of the
     * same route) come first and are kept, this middleware's items follow under
     * identifiers not used yet (draft §2.1 forbids duplicates). Returns no fields when
     * the optional metadata cannot be read: Laravel has already decided the request,
     * and a cache hiccup must not turn its answer into an error.
     *
     * @param  array<array-key, object{key: string, maxAttempts: int, decaySeconds: int|float}>  $limits
     * @return array<string, string>
     */
    private function rateLimitFields(HeaderBag $existingHeaders, string $policyName, array $limits): array
    {
        $policyItems = $existingHeaders->all('RateLimit-Policy');
        $limitItems = $existingHeaders->all('RateLimit');
        // An inner throttle writes the same identifiers to both fields, so the policy field lists them all.
        $takenIdentifiers = self::identifiers($policyItems);

        try {
            foreach (array_values($limits) as $position => $limit) {
                // `q` is a required Structured Field Integer (draft §2.1.1): a limit that cannot be one is not advertised.
                if (! self::isStructuredInteger($limit->maxAttempts)) {
                    continue;
                }

                $identifier = self::freeIdentifier($position === 0 ? $policyName : $policyName.'-'.($position + 1), $takenIdentifiers);
                $takenIdentifiers[] = strtolower($identifier);

                // Policy `w` must be a non-zero Integer (draft §2.1.3): a fractional or zero decay sends none.
                $hasWindow = self::isStructuredInteger($limit->decaySeconds) && $limit->decaySeconds > 0;
                $policyItems[] = '"'.$identifier.'";q='.$limit->maxAttempts.($hasWindow ? ';w='.$limit->decaySeconds : '');
                // Laravel clamps both at zero; `a` never exceeds `q`.
                $limitItems[] = '"'.$identifier.'";a='.$this->limiter->retriesLeft($limit->key, $limit->maxAttempts)
                    .';w='.$this->limiter->availableIn($limit->key);
            }
        } catch (Throwable) {
            return [];
        }

        return $limitItems === [] ? [] : [
            'RateLimit-Policy' => implode(', ', $policyItems),
            'RateLimit' => implode(', ', $limitItems),
        ];
    }

    /**
     * Lower-cased identifiers of items already sent, compared case-insensitively (draft §2.1).
     *
     * @param  list<string|null>  $fieldValues
     * @return list<string>
     */
    private static function identifiers(array $fieldValues): array
    {
        $identifiers = [];

        foreach ($fieldValues as $fieldValue) {
            foreach (explode(',', (string) $fieldValue) as $item) {
                $identifiers[] = strtolower(trim(explode(';', $item)[0], ' "'));
            }
        }

        return $identifiers;
    }

    /**
     * The identifier as a Structured Field String body (RFC 9651 §3.3.3): printable
     * ASCII without `"`, `\`, `,` or `;`, so it needs no escaping and splits cleanly
     * when a later middleware reads it back. Suffixed `-2`, `-3`, … while taken.
     *
     * @param  list<string>  $takenIdentifiers
     */
    private static function freeIdentifier(string $name, array $takenIdentifiers): string
    {
        $base = (string) preg_replace('/[^\x20-\x7E]|["\\\\,;]/', '', $name);
        $identifier = $base;
        $suffix = 2;

        while (in_array(strtolower($identifier), $takenIdentifiers, true)) {
            $identifier = $base.'-'.$suffix++;
        }

        return $identifier;
    }

    private static function isStructuredInteger(int|float $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= self::STRUCTURED_INTEGER_MAX;
    }
}
