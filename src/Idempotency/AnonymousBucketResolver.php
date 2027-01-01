<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

use Illuminate\Http\Request;

/**
 * @api Anonymous bucket via HMAC over configurable request components.
 *
 * Best-effort de-duplication, not an identity boundary; depends on TrustProxies for `ip`.
 *
 * The `v1:anonymous:hmac-sha256:` form names the version and algorithm over the
 * components joined by LF, keyed with the secret's exact bytes. It is pinned; a new
 * algorithm or secret makes new buckets that miss the claims of the old ones, so
 * docs/stored-formats.md rotates it with an expiry drain.
 */
final class AnonymousBucketResolver
{
    public const string BUCKET_PREFIX = 'v1:anonymous:hmac-sha256:';

    /**
     * PHP's own wrapper hides the value from every dump: var_dump, print_r,
     * var_export, VarDumper and array casts, which read private properties and
     * bypass `__debugInfo()`. It also refuses serialization. A clone shares it.
     */
    private readonly \SensitiveParameterValue $secret;

    /**
     * @param  list<'ip'|'user_agent'|'route'>  $components
     */
    public function __construct(
        #[\SensitiveParameter]
        string $secret,
        private array $components,
    ) {
        $this->secret = new \SensitiveParameterValue($secret);
    }

    public function bucket(#[\SensitiveParameter] Request $request): string
    {
        $parts = [];

        foreach ($this->components as $component) {
            $parts[] = match ($component) {
                'ip' => $request->ip() ?? '',
                'user_agent' => $request->userAgent() ?? '',
                'route' => $request->route()?->getName()
                    ?? $request->route()?->uri()
                    ?? $request->path(),
                default => '',
            };
        }

        $material = implode("\n", $parts);
        /** @var string $secret set from a string in the constructor */
        $secret = $this->secret->getValue();

        return self::BUCKET_PREFIX.hash_hmac('sha256', $material, $secret);
    }
}
