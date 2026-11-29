<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Security;

use Illuminate\Http\Request;

/**
 * @api ASVS 5.0 Level 2 (V3.4.3) CSP: the Vite-friendly policy with its nonce,
 * `'strict-dynamic'` script-src always on and `base-uri 'none'`, so an injected
 * `<base>` cannot re-point relative script URLs. `object-src 'none'`,
 * `frame-ancestors 'none'` and `form-action 'self'` come from the Vite profile.
 */
final class StrictCspPolicyBuilder implements CspPolicyBuilder
{
    private ViteFriendlyCspPolicyBuilder $vitePolicy;

    /**
     * @param  list<string>  $scriptHashes  `sha256-…` / `sha384-…` / `sha512-…` sources for inline scripts
     *
     * @throws \InvalidArgumentException when a hash is not a base64 CSP hash source
     */
    public function __construct(CspNonceProvider $nonces, array $scriptHashes = [])
    {
        $this->vitePolicy = new ViteFriendlyCspPolicyBuilder($nonces, $scriptHashes);
    }

    public function build(Request $request): string
    {
        // The Vite policy writes this directive itself; no source it adds can contain it.
        return str_replace("base-uri 'self'", "base-uri 'none'", $this->vitePolicy->build($request));
    }
}
