<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Security;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Qiick\HttpBasics\Contracts\CspPolicyBuilderContract;
use Symfony\Component\HttpFoundation\Response;

/**
 * @api Computes security headers for a response without clobbering ones already
 * present (CSP, CSP-RO, XFO, Referrer, Permissions, nosniff, HSTS). If either
 * CSP or CSP-RO is already on the response, neither kind is added: a product that
 * sets either one owns its CSP.
 */
final class SecurityHeaderBuilder
{
    /**
     * Request attribute (`true`) that lets a response's own CSP headers stand under the
     * strict profile. Set it only on the route that needs a different policy.
     */
    public const string KEEP_RESPONSE_CSP_ATTRIBUTE = 'http_basics.keep_response_csp';

    public function __construct(
        private CspPolicyBuilderContract $cspPolicyBuilder,
    ) {}

    /**
     * @return array<string, string> Header name => value to set (absent headers only).
     */
    public function forResponse(
        Request $request,
        Response $response,
        SecurityHeadersPolicyData $policy,
    ): array {
        // Request::is() with no patterns is false, so an empty list means no API routes.
        if ($request->is(...$policy->apiRoutePatterns)) {
            if (! $policy->shouldApplyBaselineOnApiRoutes) {
                return [];
            }

            return $this->baselineHeaders($request, $response, $policy);
        }

        $headers = $this->baselineHeaders($request, $response, $policy);

        $this->putIfAbsent($headers, $response, 'X-Frame-Options', $policy->xFrameOptions);

        $this->applyCsp($headers, $request, $response, $policy);

        return $headers;
    }

    /**
     * @return array<string, string>
     */
    private function baselineHeaders(Request $request, Response $response, SecurityHeadersPolicyData $policy): array
    {
        $headers = [];

        $this->putIfAbsent($headers, $response, 'X-Content-Type-Options', 'nosniff');
        $this->putIfAbsent($headers, $response, 'Referrer-Policy', $policy->referrerPolicy);
        $this->putIfAbsent($headers, $response, 'Permissions-Policy', $policy->permissionsPolicy);
        $this->applyHsts($headers, $request, $response, $policy);

        return $headers;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function applyCsp(
        array &$headers,
        Request $request,
        Response $response,
        SecurityHeadersPolicyData $policy,
    ): void {
        // Strict profile: a header some other middleware set (a telemetry report-only one,
        // say) must not switch enforcement off, so only an explicit opt-out keeps it.
        $isResponsePolicyKept = ! $policy->isCspStrict
            || $request->attributes->get(self::KEEP_RESPONSE_CSP_ATTRIBUTE) === true;

        // Product already chose a CSP surface: do not add the other kind either.
        if (
            $isResponsePolicyKept
            && (
                $response->headers->has('Content-Security-Policy')
                || $response->headers->has('Content-Security-Policy-Report-Only')
            )
        ) {
            return;
        }

        if ($policy->cspMode === CspModeEnum::Enforce || $policy->cspMode === CspModeEnum::Both) {
            $value = $this->resolveCspValue($request, $policy->csp, $policy->cspReportUri);

            $headers['Content-Security-Policy'] = $value;
        }

        if ($policy->cspMode === CspModeEnum::ReportOnly || $policy->cspMode === CspModeEnum::Both) {
            $reportOnly = $policy->cspReportOnly;

            if ($reportOnly === null || trim($reportOnly) === '') {
                $reportOnly = $this->resolveCspValue($request, $policy->csp, $policy->cspReportUri);
            } else {
                $reportOnly = $this->withReportUri(trim($reportOnly), $policy->cspReportUri);
            }

            $headers['Content-Security-Policy-Report-Only'] = $reportOnly;
        }
    }

    private function resolveCspValue(Request $request, ?string $override, ?string $reportUri): string
    {
        if (is_string($override) && trim($override) !== '') {
            return $this->withReportUri(trim($override), $reportUri);
        }

        return $this->withReportUri($this->cspPolicyBuilder->build($request), $reportUri);
    }

    /**
     * @throws InvalidArgumentException when the report URI could start another CSP directive or policy
     */
    private function withReportUri(string $policy, ?string $reportUri): string
    {
        if ($reportUri === null || trim($reportUri) === '') {
            return $policy;
        }

        $reportUri = trim($reportUri);

        // Boot already refuses this; a direct caller of the builder must not inject either.
        if (preg_match('/[\x00-\x1F\x7F;,]/', $reportUri) === 1) {
            throw new InvalidArgumentException('A CSP report-uri must be a URI without control characters, semicolons, or commas.');
        }

        return rtrim($policy, '; ').'; report-uri '.$reportUri;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function applyHsts(
        array &$headers,
        Request $request,
        Response $response,
        SecurityHeadersPolicyData $policy,
    ): void {
        if ($policy->hstsMaxAgeSeconds <= 0) {
            return;
        }

        if (! $request->isSecure()) {
            return;
        }

        $value = 'max-age='.$policy->hstsMaxAgeSeconds;

        if ($policy->shouldIncludeHstsSubdomains) {
            $value .= '; includeSubDomains';
        }

        if ($policy->shouldPreloadHsts) {
            $value .= '; preload';
        }

        $this->putIfAbsent($headers, $response, 'Strict-Transport-Security', $value);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function putIfAbsent(array &$headers, Response $response, string $name, string $value): void
    {
        if ($response->headers->has($name)) {
            return;
        }

        $headers[$name] = $value;
    }
}
