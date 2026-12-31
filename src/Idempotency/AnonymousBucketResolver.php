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
     * The secret lives outside the instance, so no dump can reach it: VarDumper and
     * var_export read private properties through an array cast, which
     * `__debugInfo()` does not cover. A dump shows only the empty handle.
     *
     * @var \WeakMap<object, string>|null
     */
    private static ?\WeakMap $secrets = null;

    /** Key into {@see self::$secrets}; a clone shares it and so keeps the secret. */
    private readonly object $secretHandle;

    /**
     * @param  list<'ip'|'user_agent'|'route'>  $components
     */
    public function __construct(
        #[\SensitiveParameter]
        string $secret,
        private array $components,
    ) {
        $this->secretHandle = new \stdClass;
        self::$secrets ??= new \WeakMap;
        self::$secrets[$this->secretHandle] = $secret;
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
        // An unserialized copy has a new handle and no secret: refuse rather than key with ''.
        $secret = self::$secrets[$this->secretHandle] ?? throw new \LogicException('The anonymous bucket secret is not available; build the resolver through its constructor.');

        return self::BUCKET_PREFIX.hash_hmac('sha256', $material, $secret);
    }
}
