<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

/**
 * @api Identifies one idempotency namespace (bucket + method + path).
 *
 * Owns the stored forms of an idempotency key (docs/stored-formats.md):
 * - the database `key_hash` names its version and digest (`v2:sha256:<hex>`);
 *   a row of this bucket with any other form is one this release cannot read,
 *   and the store refuses new claims in the bucket while it lives (fail closed);
 * - an erased row becomes a tombstone: no bucket, and a `key_hash` of
 *   `v2:tombstone:sha256:<hex>` over the bucket and the key hash, which a retry
 *   can find but which names no one without the original key;
 * - the cache key `http-basics:v1:<bucket>:<sha256 hex>` is pinned: `v1` names
 *   SHA-256, and both stores derive their records, locks and `:sealed` markers
 *   from it.
 */
final readonly class IdempotencyScope
{
    public const string KEY_HASH_PREFIX = 'v2:sha256:';

    private const string TOMBSTONE_PREFIX = 'v2:tombstone:sha256:';

    public function __construct(
        public string $bucket,
        public string $method,
        public string $path,
    ) {}

    public function cacheKey(string $key): string
    {
        return 'http-basics:v1:'.$this->bucket.':'.hash('sha256', $key);
    }

    /** @internal The database `key_hash` of a key. */
    public static function keyHash(string $key): string
    {
        return self::KEY_HASH_PREFIX.hash('sha256', $key);
    }

    /**
     * @internal The `key_hash` an erased row keeps until it expires, so a retry of
     * the same bucket and key still meets a barrier instead of a fresh claim.
     */
    public static function tombstoneHash(string $bucket, string $keyHash): string
    {
        return self::TOMBSTONE_PREFIX.hash('sha256', $bucket."\n".$keyHash);
    }

    /**
     * @internal Reconstructs a cache key from the irreversible hash in a database
     * row; null for a form this release does not know.
     */
    public static function cacheKeyFromHash(string $bucket, string $keyHash): ?string
    {
        $hexDigest = substr($keyHash, strlen(self::KEY_HASH_PREFIX));

        return str_starts_with($keyHash, self::KEY_HASH_PREFIX) && preg_match('/^[0-9a-f]{64}$/D', $hexDigest) === 1
            ? 'http-basics:v1:'.$bucket.':'.$hexDigest
            : null;
    }
}
