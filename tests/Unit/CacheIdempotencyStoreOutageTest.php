<?php

declare(strict_types=1);

/*
 * Every cache failure inside CacheIdempotencyStore must surface
 * as IdempotencyStoreException (a 503 with Retry-After), and a marker the cache did
 * not store must never let the handler run.
 */

use Illuminate\Cache\ArrayStore;
use Qiick\HttpBasics\Idempotency\CacheIdempotencyStore;
use Qiick\HttpBasics\Idempotency\ClaimOutcomeEnum;
use Qiick\HttpBasics\Idempotency\IdempotencyClaimData;
use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;
use Qiick\HttpBasics\Idempotency\IdempotencyStoreException;
use Qiick\HttpBasics\Idempotency\ReplayableResponseData;
use Qiick\HttpBasics\Tests\Support\FaultyCacheRepository;

/**
 * @return array{CacheIdempotencyStore, FaultyCacheRepository, IdempotencyScopeData}
 */
function outageCacheStore(): array
{
    $repository = new FaultyCacheRepository(new ArrayStore);

    return [
        new CacheIdempotencyStore($repository, ttlSeconds: 3600, lockTtlSeconds: 30, staleAfterSeconds: 5),
        $repository,
        new IdempotencyScopeData('bucket-a', 'POST', '/items'),
    ];
}

function isLockFree(FaultyCacheRepository $repository, IdempotencyScopeData $scope, string $key): bool
{
    return $repository->getStore()->lock($scope->cacheKey($key).':lock', 1, 'probe')->get();
}

it('turns a failed record read in claim() into a store failure', function (): void {
    [$store, $repository, $scope] = outageCacheStore();
    $repository->isGetThrowing = true;

    expect(fn () => $store->claim($scope, 'k', 'fp', new DateTimeImmutable, idempotencyContext()))->toThrow(IdempotencyStoreException::class);
});

it('never answers New when the in-progress marker was not stored', function (Closure $breakWrites): void {
    [$store, $repository, $scope] = outageCacheStore();
    $breakWrites($repository);

    expect(fn () => $store->claim($scope, 'k', 'fp', new DateTimeImmutable, idempotencyContext()))
        ->toThrow(IdempotencyStoreException::class, 'Failed to write idempotency marker.')
        ->and($repository->get($scope->cacheKey('k')))->toBeNull()
        ->and(isLockFree($repository, $scope, 'k'))->toBeTrue();
})->with([
    'refused' => [static function (FaultyCacheRepository $repository): void {
        $repository->isPutRefused = static fn (string $key): bool => true;
    }],
    'thrown' => [static function (FaultyCacheRepository $repository): void {
        $repository->isPutThrowing = static fn (string $key): bool => true;
    }],
]);

it('seals the key when the record cannot be read after the handler ran', function (Closure $finish): void {
    [$store, $repository, $scope] = outageCacheStore();
    $now = new DateTimeImmutable;
    $claim = $store->claim($scope, 'k', 'fp', $now, idempotencyContext());
    $repository->isGetThrowing = true;

    $finish($store, $claim, $now);

    $repository->isGetThrowing = false;

    // Without the seal the marker would go stale and this retry would run the handler again.
    expect($store->claim($scope, 'k', 'fp', $now->modify('+1 hour'), idempotencyContext())->outcome)->toBe(ClaimOutcomeEnum::NotReplayable)
        ->and(isLockFree($repository, $scope, 'k'))->toBeTrue();
})->with([
    'complete' => [static function (CacheIdempotencyStore $store, IdempotencyClaimData $claim, DateTimeImmutable $now): void {
        expect(fn () => $store->complete($claim, new ReplayableResponseData(201, [], 'ok'), $now))
            ->toThrow(IdempotencyStoreException::class, 'Failed to persist idempotent response; sealed unreplayable.');
    }],
    'seal' => [static function (CacheIdempotencyStore $store, IdempotencyClaimData $claim, DateTimeImmutable $now): void {
        $store->sealUnreplayable($claim, $now);
    }],
]);

it('seals the key when the record is gone after the handler ran', function (Closure $finish): void {
    [$store, $repository, $scope] = outageCacheStore();
    $now = new DateTimeImmutable;
    $claim = $store->claim($scope, 'k', 'fp', $now, idempotencyContext());
    // `cache:clear` during a deploy, or an eviction, while the handler runs.
    $repository->forget($scope->cacheKey('k'));

    $finish($store, $claim, $now);

    // The client was told to retry: without the seal that retry would run the handler again.
    expect($store->claim($scope, 'k', 'fp', $now->modify('+59 minutes'), idempotencyContext())->outcome)->toBe(ClaimOutcomeEnum::NotReplayable)
        ->and(isLockFree($repository, $scope, 'k'))->toBeTrue();
})->with([
    'complete' => [static function (CacheIdempotencyStore $store, IdempotencyClaimData $claim, DateTimeImmutable $now): void {
        expect(fn () => $store->complete($claim, new ReplayableResponseData(201, [], 'ok'), $now))
            ->toThrow(IdempotencyStoreException::class, 'Failed to persist idempotent response; sealed unreplayable.');
    }],
    'seal' => [static function (CacheIdempotencyStore $store, IdempotencyClaimData $claim, DateTimeImmutable $now): void {
        $store->sealUnreplayable($claim, $now);
    }],
]);

it('keeps the lock when the record is gone and the seal marker cannot be written', function (): void {
    [$store, $repository, $scope] = outageCacheStore();
    $now = new DateTimeImmutable;
    $claim = $store->claim($scope, 'k', 'fp', $now, idempotencyContext());
    $repository->forget($scope->cacheKey('k'));
    $repository->isPutRefused = static fn (string $key): bool => true;

    expect(fn () => $store->sealUnreplayable($claim, $now))->toThrow(IdempotencyStoreException::class, 'Failed to seal unreplayable marker.')
        ->and(isLockFree($repository, $scope, 'k'))->toBeFalse();
});

it('leaves the record of another claim alone when the lease no longer matches', function (Closure $finish, string $message): void {
    [$store, $repository, $scope] = outageCacheStore();
    $now = new DateTimeImmutable;
    $store->claim($scope, 'k', 'fp', $now, idempotencyContext());
    $record = $repository->get($scope->cacheKey('k'));

    expect(fn () => $finish($store, new IdempotencyClaimData(ClaimOutcomeEnum::New, null, 'taken-over', $scope, 'k'), $now))
        ->toThrow(IdempotencyStoreException::class, $message)
        ->and($repository->get($scope->cacheKey('k')))->toBe($record)
        ->and($store->claim($scope, 'k', 'fp', $now, idempotencyContext())->outcome)->toBe(ClaimOutcomeEnum::Conflict);
})->with([
    'complete' => [
        static fn (CacheIdempotencyStore $store, IdempotencyClaimData $claim, DateTimeImmutable $now) => $store->complete($claim, new ReplayableResponseData(201, [], 'ok'), $now),
        'Idempotency lease mismatch on complete.',
    ],
    'seal' => [
        static fn (CacheIdempotencyStore $store, IdempotencyClaimData $claim, DateTimeImmutable $now) => $store->sealUnreplayable($claim, $now),
        'Idempotency lease mismatch on seal.',
    ],
]);

it('reports the failed read when neither the record nor the seal marker can be used', function (Closure $finish, string $message): void {
    [$store, $repository, $scope] = outageCacheStore();
    $now = new DateTimeImmutable;
    $claim = $store->claim($scope, 'k', 'fp', $now, idempotencyContext());
    $repository->isGetThrowing = true;
    $repository->isPutRefused = static fn (string $key): bool => true;

    expect(fn () => $finish($store, $claim, $now))->toThrow(IdempotencyStoreException::class, $message)
        // Nothing durable says the handler ran, so the lock stays until lock_ttl.
        ->and(isLockFree($repository, $scope, 'k'))->toBeFalse();
})->with([
    'complete' => [
        static fn (CacheIdempotencyStore $store, IdempotencyClaimData $claim, DateTimeImmutable $now) => $store->complete($claim, new ReplayableResponseData(201, [], 'ok'), $now),
        'Failed to persist idempotent response and to seal it unreplayable.',
    ],
    'seal' => [
        static fn (CacheIdempotencyStore $store, IdempotencyClaimData $claim, DateTimeImmutable $now) => $store->sealUnreplayable($claim, $now),
        'Failed to read idempotency marker.',
    ],
]);

it('abandons on a best-effort basis when the cache fails, still freeing the lock', function (): void {
    [$store, $repository, $scope] = outageCacheStore();
    $now = new DateTimeImmutable;
    $claim = $store->claim($scope, 'k', 'fp', $now, idempotencyContext());
    $repository->isGetThrowing = true;

    $store->abandon($claim, $now);

    expect(isLockFree($repository, $scope, 'k'))->toBeTrue();
});

it('still abandons normally once the cache works', function (): void {
    [$store, $repository, $scope] = outageCacheStore();
    $now = new DateTimeImmutable;
    $claim = $store->claim($scope, 'k', 'fp', $now, idempotencyContext());

    $store->abandon($claim, $now);

    // A New claim right away means the marker is gone and the lock is free.
    expect($repository->get($scope->cacheKey('k')))->toBeNull()
        ->and($store->claim($scope, 'k', 'fp', $now, idempotencyContext())->outcome)->toBe(ClaimOutcomeEnum::New);
});

it('leaves a foreign marker and its lock alone on abandon', function (): void {
    [$store, $repository, $scope] = outageCacheStore();
    $now = new DateTimeImmutable;
    $store->claim($scope, 'k', 'fp', $now, idempotencyContext());

    $store->abandon(new IdempotencyClaimData(ClaimOutcomeEnum::New, null, 'someone-else', $scope, 'k'), $now);

    expect($repository->get($scope->cacheKey('k')))->toBeArray()
        ->and(isLockFree($repository, $scope, 'k'))->toBeFalse();
});

it('omits the backend cause of a failed marker write because it can contain the lease', function (): void {
    [$store, $repository, $scope] = outageCacheStore();
    $repository->isPutThrowing = static fn (string $key): bool => true;

    try {
        $store->claim($scope, 'k', 'fp', new DateTimeImmutable, idempotencyContext());
        $this->fail('The marker write failure must be reported.');
    } catch (IdempotencyStoreException $exception) {
        expect($exception->getMessage())->toBe('Failed to write idempotency marker.')
            ->and($exception->getPrevious())->toBeNull();
    }
});
