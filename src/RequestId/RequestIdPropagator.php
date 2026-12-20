<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\RequestId;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\PendingRequest;
use Psr\Http\Message\RequestInterface;

/**
 * @api Propagates only when allowed_hosts is non-empty and host[:port] matches.
 * Default allowed_hosts=[] → never propagates. Explicit ['*'] = all hosts (documented opt-in).
 *
 * Decision happens at send time from the actual request URI (including redirect
 * follow-ups). Caller-supplied X-Request-Id (any case) always wins on the first
 * hop; this never appends a second value. Cross-host/port redirects strip the
 * header and re-decide from the allowlist for the new URI.
 *
 * Redirect following is left to Guzzle's `allow_redirects` (which strips
 * Authorization and Cookie across origins). This middleware only adjusts
 * X-Request-Id on each hop that Guzzle actually sends.
 */
final class RequestIdPropagator
{
    /**
     * @param  list<string>  $allowedHosts  Host or host:port entries; `*` = all.
     */
    public function __construct(
        private array $allowedHosts,
        private RequestIdResolver $resolver,
    ) {}

    /**
     * @return array<string, string>
     */
    public function headersForHost(string $host, ?int $port = null): array
    {
        if ($this->allowedHosts === [] || ! $this->hostIsAllowed($host, $port)) {
            return [];
        }

        $current = $this->resolver->current();

        if ($current === null) {
            return [];
        }

        return $current->outboundHeaders();
    }

    /**
     * Registers Guzzle middleware that decides from the URI about to be sent,
     * including each redirect hop Guzzle follows. The $url argument is ignored
     * for allowlisting. Guzzle's allow_redirects is left intact so credentials
     * are stripped across origins.
     */
    public function applyTo(PendingRequest $pending, string $url = ''): PendingRequest
    {
        return $pending->withMiddleware(function (callable $handler): callable {
            return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
                /** @var array<string, mixed> $guzzleOptions */
                $guzzleOptions = $options;
                // __redirect_count is set by Guzzle before each followed hop.
                $isFirstHop = ! isset($guzzleOptions['__redirect_count']);

                /** @var callable(RequestInterface, array<string, mixed>): PromiseInterface $nextHandler */
                $nextHandler = $handler;

                return $nextHandler($this->decorate($request, shouldCallerWin: $isFirstHop), $guzzleOptions);
            };
        });
    }

    private function decorate(RequestInterface $request, bool $shouldCallerWin): RequestInterface
    {
        if ($shouldCallerWin && $this->psrHasRequestId($request)) {
            return $request;
        }

        $request = $this->psrWithoutRequestId($request);

        $uri = $request->getUri();
        $host = $uri->getHost();
        $port = $uri->getPort();

        if ($port === null) {
            $port = $uri->getScheme() === 'https' ? 443 : 80;
        }

        $headers = $this->headersForHost($host, $port);

        if ($headers === []) {
            return $request;
        }

        return $request->withHeader(RequestIdData::HEADER, $headers[RequestIdData::HEADER]);
    }

    private function hostIsAllowed(string $host, ?int $port): bool
    {
        $normalizedHost = $this->canonicalHost($host);

        foreach ($this->allowedHosts as $allowed) {
            if ($allowed === '*') {
                return true;
            }

            $split = $this->splitAllowedHost($allowed);

            if ($split === null) {
                continue;
            }

            [$allowedHost, $allowedPort] = $split;

            if (strcasecmp($allowedHost, $normalizedHost) !== 0) {
                continue;
            }

            if ($allowedPort === null || ($port !== null && $allowedPort === $port)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Guzzle reports an IPv6 host with brackets; allowlists may use either form.
     * Brackets around a DNS name are not a host, and IPv6 spellings are canonicalised.
     *
     * @return array{0: string, 1: int|null}|null Null when the entry cannot name a host.
     */
    private function splitAllowedHost(string $allowed): ?array
    {
        $allowed = trim($allowed);

        if (str_starts_with($allowed, '[')) {
            if (preg_match('/\A\[([^\]]+)\](?::(\d{1,5}))?\z/', $allowed, $matches) !== 1) {
                return null;
            }

            if (! is_string(filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6))) {
                return null;
            }

            $port = isset($matches[2]) ? (int) $matches[2] : null;

            if ($port !== null && ($port < 1 || $port > 65535)) {
                return null;
            }

            return [$this->canonicalHost($matches[1]), $port];
        }

        // A bare IPv6 address has more than one colon, so a trailing :port would be ambiguous.
        if (substr_count($allowed, ':') > 1) {
            if (! is_string(filter_var($allowed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6))) {
                return null;
            }

            return [$this->canonicalHost($allowed), null];
        }

        if (preg_match('/\A(.+):(\d{1,5})\z/', $allowed, $matches) === 1) {
            return [$matches[1], (int) $matches[2]];
        }

        return [$allowed, null];
    }

    private function canonicalHost(string $host): string
    {
        // Guzzle may report IPv6 with brackets. Brackets around a DNS name are not a host.
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $unwrappedHost = substr($host, 1, -1);

            if (! is_string(filter_var($unwrappedHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6))) {
                return $host;
            }

            $host = $unwrappedHost;
        }

        $ipv6 = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);

        if (! is_string($ipv6)) {
            return $host;
        }

        $packed = inet_pton($ipv6);

        if ($packed === false) {
            return $ipv6;
        }

        $canonical = inet_ntop($packed);

        return is_string($canonical) ? $canonical : $ipv6;
    }

    private function psrHasRequestId(RequestInterface $request): bool
    {
        foreach ($request->getHeaders() as $name => $values) {
            if (strcasecmp($name, RequestIdData::HEADER) !== 0) {
                continue;
            }

            foreach ($values as $value) {
                if (is_string($value) && $value !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    private function psrWithoutRequestId(RequestInterface $request): RequestInterface
    {
        foreach (array_keys($request->getHeaders()) as $name) {
            if (strcasecmp($name, RequestIdData::HEADER) === 0) {
                return $request->withoutHeader($name);
            }
        }

        return $request;
    }
}
