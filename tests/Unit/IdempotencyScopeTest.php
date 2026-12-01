<?php

declare(strict_types=1);

use Qiick\HttpBasics\Idempotency\IdempotencyScope;

it('pins the stored key hash, tombstone and cache key forms', function (): void {
    $keyHash = 'v2:sha256:'.hash('sha256', 'request-key');

    expect(IdempotencyScope::keyHash('request-key'))->toBe($keyHash)
        ->and(IdempotencyScope::tombstoneHashes('bucket-a', $keyHash))->toBe(['v2:tombstone:hmac-sha256:'.hash_hmac('sha256', "bucket-a\n".$keyHash, (string) config('app.key'))])
        ->and(IdempotencyScope::bucketTombstoneHashes('bucket-a'))->toBe(['v2:tombstone-bucket:hmac-sha256:'.hash_hmac('sha256', 'bucket-a', (string) config('app.key'))])
        ->and((new IdempotencyScope('bucket-a', 'POST', '/items'))->cacheKey('request-key'))->toBe('http-basics:v1:bucket-a:'.hash('sha256', 'request-key'))
        ->and(IdempotencyScope::cacheKeyFromHash('bucket-a', $keyHash))->toBe('http-basics:v1:bucket-a:'.hash('sha256', 'request-key'));
});

it('refuses to rebuild a cache key from a key hash in another form', function (string $keyHash): void {
    expect(IdempotencyScope::cacheKeyFromHash('bucket-a', $keyHash))->toBeNull();
})->with([
    'another tag of the same length' => ['v9:sha256:'.hash('sha256', 'request-key')],
    'an untagged digest' => [hash('sha256', 'request-key')],
    'the current tag over a short digest' => ['v2:sha256:abc'],
]);

it('keys tombstones with the app key and every previous key, and has none without one', function (): void {
    config()->set('app.key', 'current-key');
    config()->set('app.previous_keys', ['previous-key', '']);

    expect(IdempotencyScope::tombstoneHashes('bucket-a', 'v2:sha256:x'))->toBe([
        'v2:tombstone:hmac-sha256:'.hash_hmac('sha256', "bucket-a\nv2:sha256:x", 'current-key'),
        'v2:tombstone:hmac-sha256:'.hash_hmac('sha256', "bucket-a\nv2:sha256:x", 'previous-key'),
    ]);

    config()->set('app.key', '');
    config()->set('app.previous_keys', []);

    expect(IdempotencyScope::tombstoneHashes('bucket-a', 'v2:sha256:x'))->toBe([])
        ->and(IdempotencyScope::bucketTombstoneHashes('bucket-a'))->toBe([]);
});

it('reads only the current key hash form', function (): void {
    expect(IdempotencyScope::isReadableKeyHash(IdempotencyScope::keyHash('request-key')))->toBeTrue()
        ->and(IdempotencyScope::isReadableKeyHash('v2:sha256:'.str_repeat('G', 64)))->toBeFalse()
        ->and(IdempotencyScope::isReadableKeyHash('v9:sha256:'.hash('sha256', 'request-key')))->toBeFalse();
});
