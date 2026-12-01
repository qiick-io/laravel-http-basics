<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

use Illuminate\Http\Request;

/**
 * @api Anonymous bucket via HMAC over configurable request components.
 *
 * Best-effort de-duplication, not an identity boundary; depends on TrustProxies for `ip`.
 *
 * The `anon:` form is bucket version 1 (`bucket_version`): HMAC-SHA-256 over the
 * components joined by LF, keyed with the secret's exact bytes. It is pinned; a new
 * algorithm or secret makes new buckets that miss the claims of the old ones, so
 * docs/stored-formats.md rotates it with an expiry drain.
 */
final class AnonymousBucketResolver
{
    /**
     * @param  list<'ip'|'user_agent'|'route'>  $components
     */
    public function __construct(
        private string $secret,
        private array $components,
    ) {}

    public function bucket(Request $request): string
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

        return 'anon:'.hash_hmac('sha256', $material, $this->secret);
    }
}
