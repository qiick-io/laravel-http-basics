<?php

declare(strict_types=1);

use Qiick\HttpBasics\Idempotency\IdempotencyScope;

it('pins the stored key hash, tombstone and cache key forms', function (): void {
    $keyHash = 'v2:sha256:'.hash('sha256', 'request-key');

    expect(IdempotencyScope::keyHash('request-key'))->toBe($keyHash)
        ->and(IdempotencyScope::tombstoneHash('bucket-a', $keyHash))->toBe('v2:tombstone:sha256:'.hash('sha256', "bucket-a\n".$keyHash))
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
