<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Http;

use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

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

    /**
     * The named limiter the current request is going through. Set just before
     * `handleRequest()` runs: Laravel resolves middleware per request, so it is never
     * shared between two requests.
     */
    private string $policyName = self::UNNAMED_POLICY;

    /**
     * @param  Request  $request
     * @param  string  $limiterName
     */
    protected function handleRequestUsingNamedLimiter($request, Closure $next, $limiterName, Closure $limiter)
    {
        $this->policyName = $limiterName;

        return parent::handleRequestUsingNamedLimiter($request, $next, $limiterName, $limiter);
    }

    /**
     * Adds the fields to a passed response and to the 429 Laravel builds when a
     * limit is exhausted. An exception thrown further down the stack (after the
     * limiter let the request through) is left alone: it is not a throttling answer.
     *
     * @param  Request  $request
     * @param  array<array-key, object{key: string, maxAttempts: int, decaySeconds: int}>  $limits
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
            // Laravel throws ThrottleRequestsException, or HttpResponseException when the
            // limit has a response callback; both are RuntimeExceptions.
            if (! $hasReachedNext) {
                $rateLimitFields = $this->rateLimitFields($policyName, $limits);

                if ($exception instanceof ThrottleRequestsException) {
                    $exception->setHeaders($exception->getHeaders() + $rateLimitFields);
                } elseif ($exception instanceof HttpResponseException) {
                    $exception->getResponse()->headers->add($rateLimitFields);
                }
            }

            throw $exception;
        }

        // Draft §5: servers should avoid the fields on redirects.
        if ($response instanceof Response && ! $response->isRedirection()) {
            $response->headers->add($this->rateLimitFields($policyName, $limits));
        }

        return $response;
    }

    /**
     * @param  array<array-key, object{key: string, maxAttempts: int, decaySeconds: int}>  $limits
     * @return array{RateLimit-Policy: string, RateLimit: string}
     */
    private function rateLimitFields(string $policyName, array $limits): array
    {
        $policyItems = [];
        $limitItems = [];

        foreach (array_values($limits) as $position => $limit) {
            $identifier = self::structuredString($position === 0 ? $policyName : $policyName.'-'.($position + 1));

            // Policy `w` must be non-zero (draft §2.1.3); a zero-second decay sends no window.
            $policyItems[] = $identifier.';q='.$limit->maxAttempts.($limit->decaySeconds > 0 ? ';w='.$limit->decaySeconds : '');
            $limitItems[] = $identifier.';a='.$this->limiter->retriesLeft($limit->key, $limit->maxAttempts)
                .';w='.$this->limiter->availableIn($limit->key);
        }

        return [
            'RateLimit-Policy' => implode(', ', $policyItems),
            'RateLimit' => implode(', ', $limitItems),
        ];
    }

    /**
     * A Structured Field String (RFC 9651 §3.3.3): printable ASCII only, with `"` and
     * `\` escaped. A limiter name outside that range loses the offending characters
     * rather than producing a field clients must reject.
     */
    private static function structuredString(string $value): string
    {
        $printable = (string) preg_replace('/[^\x20-\x7E]/', '', $value);

        return '"'.addcslashes($printable, '"\\').'"';
    }
}
