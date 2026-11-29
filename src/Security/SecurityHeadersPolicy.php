<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Security;

/**
 * @api Immutable security-header settings for one app. Built from
 * `http-basics.security` (+ the locale API route patterns) by the service provider.
 */
final readonly class SecurityHeadersPolicy
{
    /** @var list<string> */
    public array $apiRoutePatterns;

    /**
     * @param  list<string>|null  $apiRoutePatterns  Null uses the default API route patterns.
     */
    public function __construct(
        public bool $isEnabled = true,
        public string $xFrameOptions = 'DENY',
        public string $referrerPolicy = 'strict-origin-when-cross-origin',
        public string $permissionsPolicy = 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        public CspModeEnum $cspMode = CspModeEnum::Enforce,
        public ?string $csp = null,
        public ?string $cspReportOnly = null,
        public ?string $cspReportUri = null,
        public int $hstsMaxAgeSeconds = 0,
        public bool $shouldIncludeHstsSubdomains = false,
        public bool $shouldPreloadHsts = false,
        public bool $shouldApplyBaselineOnApiRoutes = true,
        ?array $apiRoutePatterns = null,
        // A per-request CSP nonce, handed to Vite before the handler renders (S2).
        public bool $shouldIssueCspNonce = false,
        // The strict (ASVS) profile: the package's CSP replaces one already on the response
        // unless the request opts out with SecurityHeaderBuilder::KEEP_RESPONSE_CSP_ATTRIBUTE.
        public bool $isCspStrict = false,
    ) {
        $this->apiRoutePatterns = $apiRoutePatterns ?? ['api/*', 'mcp', 'mcp/*'];
    }
}
