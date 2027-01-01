<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

use Illuminate\Cache\Repository;

/**
 * @internal Last-resort seal for a key whose handler ran but whose record could not be
 * written, neither with the response nor as a sealed record.
 *
 * Without it the record stays "in progress", goes stale, and a retry takes it
 * over and runs the handler a second time. A small separate cache entry often
 * still lands when the record write failed (a database outage behind a working
 * cache, a response too large for one cache item). claim() checks it after a
 * completed record: the marker names no lease, so it may come from an earlier
 * claimant whose key another request has taken over and completed since.
 */
final class SealedKeyMarker
{
    private const string SUFFIX = ':sealed';

    public function __construct(
        private Repository $cache,
        private int $ttlSeconds,
    ) {}

    /** The marker of a database row's `key_hash`, null for a form this release does not know. */
    public static function key(string $bucket, string $keyHash): ?string
    {
        $cacheKey = IdempotencyScopeData::cacheKeyFromHash($bucket, $keyHash);

        return $cacheKey === null ? null : $cacheKey.self::SUFFIX;
    }

    /**
     * @return bool whether the marker was stored
     */
    public function mark(IdempotencyScopeData $scope, #[\SensitiveParameter] string $key): bool
    {
        try {
            return $this->cache->put($scope->cacheKey($key).self::SUFFIX, true, $this->ttlSeconds);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @phpstan-impure another request may mark the key between two reads
     *
     * @throws IdempotencyStoreException when the cache cannot be read
     */
    public function isMarked(IdempotencyScopeData $scope, #[\SensitiveParameter] string $key): bool
    {
        try {
            return $this->cache->get($scope->cacheKey($key).self::SUFFIX) === true;
        } catch (\Throwable) {
            throw new IdempotencyStoreException('Failed to read idempotency seal.');
        }
    }
}
