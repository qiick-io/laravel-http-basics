<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Security;

use Illuminate\Http\Request;
use Qiick\HttpBasics\Contracts\CspNonceProviderContract;
use Qiick\HttpBasics\Contracts\CspPolicyBuilderContract;

/**
 * @api ASVS 5.0 Level 2 (V3.4.3) CSP: the Vite-friendly policy, but script-src holds
 * only the request nonce, `'strict-dynamic'` and the configured hashes (no
 * `'unsafe-inline'` / `'unsafe-eval'` / host sources), and `base-uri 'none'`, so an
 * injected `<base>` cannot re-point relative script URLs. `object-src 'none'`,
 * `frame-ancestors 'none'` and `form-action 'self'` come from the Vite profile.
 */
final class StrictCspPolicyBuilder implements CspPolicyBuilderContract
{
    private ViteFriendlyCspPolicyBuilder $vitePolicy;

    /**
     * @param  list<string>  $scriptHashes  `sha256-…` / `sha384-…` / `sha512-…` sources for inline scripts
     *
     * @throws \InvalidArgumentException when a hash is not a base64 CSP hash source
     */
    public function __construct(CspNonceProviderContract $nonces, array $scriptHashes = [])
    {
        $this->vitePolicy = new ViteFriendlyCspPolicyBuilder($nonces, $scriptHashes, isStrict: true);
    }

    public function build(Request $request): string
    {
        return $this->vitePolicy->build($request);
    }
}
