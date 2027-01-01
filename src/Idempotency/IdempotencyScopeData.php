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
 *   `v2:tombstone:hmac-sha256:<hex>`, keyed with the app key over the bucket and
 *   the key hash: a retry can find it, but nobody can link it to a subject from
 *   the stored data and guessable buckets or keys without the app key. A row
 *   whose key hash this release cannot read becomes a bucket tombstone
 *   (`v2:tombstone-bucket:hmac-sha256:<hex>` over the bucket alone), which keeps
 *   refusing new claims in that bucket until it expires;
 * - the cache key `http-basics:v1:<bucket>:<sha256 hex>` is pinned: `v1` names
 *   SHA-256, and both stores derive their records, locks and `:sealed` markers
 *   from it.
 */
final readonly class IdempotencyScopeData
{
    public const string KEY_HASH_PREFIX = 'v2:sha256:';

    private const string TOMBSTONE_PREFIX = 'v2:tombstone:hmac-sha256:';

    private const string BUCKET_TOMBSTONE_PREFIX = 'v2:tombstone-bucket:hmac-sha256:';

    public function __construct(
        public string $bucket,
        public string $method,
        public string $path,
    ) {}

    public function cacheKey(#[\SensitiveParameter] string $key): string
    {
        return 'http-basics:v1:'.$this->bucket.':'.hash('sha256', $key);
    }

    /** @internal The database `key_hash` of a key. */
    public static function keyHash(#[\SensitiveParameter] string $key): string
    {
        return self::KEY_HASH_PREFIX.hash('sha256', $key);
    }

    /**
     * @internal The `key_hash` values an erased row of this key may hold until it
     * expires, one per app key (`APP_KEY` first, then `APP_PREVIOUS_KEYS`), so a
     * retry still meets a barrier after a key rotation. Empty without an app key.
     *
     * @return list<string>
     */
    public static function tombstoneHashes(string $bucket, string $keyHash): array
    {
        return self::keyedDigests(self::TOMBSTONE_PREFIX, $bucket."\n".$keyHash);
    }

    /**
     * @internal The `key_hash` values of an erased row whose key hash this release
     * could not read: it blocks the whole bucket, as the row did, until it expires.
     *
     * @return list<string>
     */
    public static function bucketTombstoneHashes(string $bucket): array
    {
        return self::keyedDigests(self::BUCKET_TOMBSTONE_PREFIX, $bucket);
    }

    /** @internal Whether a stored `key_hash` is in the one form this release reads. */
    public static function isReadableKeyHash(string $keyHash): bool
    {
        return str_starts_with($keyHash, self::KEY_HASH_PREFIX)
            && preg_match('/^[0-9a-f]{64}$/D', substr($keyHash, strlen(self::KEY_HASH_PREFIX))) === 1;
    }

    /**
     * @return list<string>
     */
    private static function keyedDigests(string $prefix, string $material): array
    {
        $previousKeys = config('app.previous_keys', []);
        $appKeys = array_filter(
            [config('app.key'), ...(is_array($previousKeys) ? $previousKeys : [])],
            static fn (mixed $appKey): bool => is_string($appKey) && $appKey !== '',
        );

        return array_values(array_map(
            static fn (string $appKey): string => $prefix.hash_hmac('sha256', $material, $appKey),
            $appKeys,
        ));
    }

    /**
     * @internal Reconstructs a cache key from the irreversible hash in a database
     * row; null for a form this release does not know.
     */
    public static function cacheKeyFromHash(string $bucket, string $keyHash): ?string
    {
        return self::isReadableKeyHash($keyHash)
            ? 'http-basics:v1:'.$bucket.':'.substr($keyHash, strlen(self::KEY_HASH_PREFIX))
            : null;
    }
}
