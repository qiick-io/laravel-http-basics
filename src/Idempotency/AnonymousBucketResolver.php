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
     * @param  list<'ip'|'user_agent'|'route'>  $components
     */
    public function __construct(
        #[\SensitiveParameter]
        private string $secret,
        private array $components,
    ) {}

    /**
     * Dumps and debuggers show the components, never the HMAC secret.
     *
     * @return array{secret: string, components: list<'ip'|'user_agent'|'route'>}
     */
    public function __debugInfo(): array
    {
        return [
            'secret' => '[REDACTED]',
            'components' => $this->components,
        ];
    }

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

        return self::BUCKET_PREFIX.hash_hmac('sha256', $material, $this->secret);
    }
}
