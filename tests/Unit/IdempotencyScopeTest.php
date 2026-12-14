<?php

declare(strict_types=1);

use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;

it('pins the stored key hash, tombstone and cache key forms', function (): void {
    $keyHash = 'v2:sha256:'.hash('sha256', 'request-key');

    expect(IdempotencyScopeData::keyHash('request-key'))->toBe($keyHash)
        ->and(IdempotencyScopeData::tombstoneHashes('bucket-a', $keyHash))->toBe(['v2:tombstone:hmac-sha256:'.hash_hmac('sha256', "bucket-a\n".$keyHash, (string) config('app.key'))])
        ->and(IdempotencyScopeData::bucketTombstoneHashes('bucket-a'))->toBe(['v2:tombstone-bucket:hmac-sha256:'.hash_hmac('sha256', 'bucket-a', (string) config('app.key'))])
        ->and((new IdempotencyScopeData('bucket-a', 'POST', '/items'))->cacheKey('request-key'))->toBe('http-basics:v1:bucket-a:'.hash('sha256', 'request-key'))
        ->and(IdempotencyScopeData::cacheKeyFromHash('bucket-a', $keyHash))->toBe('http-basics:v1:bucket-a:'.hash('sha256', 'request-key'));
});

it('refuses to rebuild a cache key from a key hash in another form', function (string $keyHash): void {
    expect(IdempotencyScopeData::cacheKeyFromHash('bucket-a', $keyHash))->toBeNull();
})->with([
    'another tag of the same length' => ['v9:sha256:'.hash('sha256', 'request-key')],
    'an untagged digest' => [hash('sha256', 'request-key')],
    'the current tag over a short digest' => ['v2:sha256:abc'],
]);

it('keys tombstones with the app key and every previous key, and has none without one', function (): void {
    config()->set('app.key', 'current-key');
    config()->set('app.previous_keys', ['previous-key', '']);

    expect(IdempotencyScopeData::tombstoneHashes('bucket-a', 'v2:sha256:x'))->toBe([
        'v2:tombstone:hmac-sha256:'.hash_hmac('sha256', "bucket-a\nv2:sha256:x", 'current-key'),
        'v2:tombstone:hmac-sha256:'.hash_hmac('sha256', "bucket-a\nv2:sha256:x", 'previous-key'),
    ]);

    config()->set('app.key', '');
    config()->set('app.previous_keys', []);

    expect(IdempotencyScopeData::tombstoneHashes('bucket-a', 'v2:sha256:x'))->toBe([])
        ->and(IdempotencyScopeData::bucketTombstoneHashes('bucket-a'))->toBe([]);
});

it('reads only the current key hash form', function (): void {
    expect(IdempotencyScopeData::isReadableKeyHash(IdempotencyScopeData::keyHash('request-key')))->toBeTrue()
        ->and(IdempotencyScopeData::isReadableKeyHash('v2:sha256:'.str_repeat('G', 64)))->toBeFalse()
        ->and(IdempotencyScopeData::isReadableKeyHash('v9:sha256:'.hash('sha256', 'request-key')))->toBeFalse();
});
