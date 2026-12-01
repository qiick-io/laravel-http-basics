<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

/**
 * @api Identifies one idempotency namespace (bucket + method + path).
 *
 * Owns the stored forms of an idempotency key (docs/stored-formats.md):
 * - the database `key_hash` names its version and digest (`v2:sha256:<hex>`);
 *   rows written by beta.2 and earlier hold the bare SHA-256 hex, which every
 *   lookup still matches until they expire;
 * - the cache key `http-basics:v1:<bucket>:<sha256 hex>` is pinned: `v1` names
 *   SHA-256, and both stores derive their records, locks and `:sealed` markers
 *   from it, so every claim on one key, in any stored form, contends for the
 *   same lock. A new digest must keep this lock identity until every claim of
 *   the old release has expired.
 */
final readonly class IdempotencyScope
{
    private const string KEY_HASH_PREFIX = 'v2:sha256:';

    public function __construct(
        public string $bucket,
        public string $method,
        public string $path,
    ) {}

    public function cacheKey(string $key): string
    {
        return 'http-basics:v1:'.$this->bucket.':'.hash('sha256', $key);
    }

    /** @internal The database `key_hash` written for a new claim. */
    public static function keyHash(string $key): string
    {
        return self::KEY_HASH_PREFIX.hash('sha256', $key);
    }

    /**
     * @internal Every `key_hash` a row for this key can hold: the current form
     * first, then the legacy bare SHA-256 hex.
     *
     * @return list<string>
     */
    public static function keyHashes(string $key): array
    {
        return [self::keyHash($key), hash('sha256', $key)];
    }

    /**
     * @internal Reconstructs a cache key from the irreversible hash in a database
     * row, in its current or legacy form; null for a form this release does not
     * know (a row written by a newer release).
     */
    public static function cacheKeyFromHash(string $bucket, string $keyHash): ?string
    {
        $hexDigest = str_starts_with($keyHash, self::KEY_HASH_PREFIX) ? substr($keyHash, strlen(self::KEY_HASH_PREFIX)) : $keyHash;

        return preg_match('/^[0-9a-f]{64}$/D', $hexDigest) === 1 ? 'http-basics:v1:'.$bucket.':'.$hexDigest : null;
    }
}
