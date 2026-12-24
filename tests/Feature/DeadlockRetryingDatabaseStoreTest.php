<?php

declare(strict_types=1);

use Carbon\CarbonInterval;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Qiick\HttpBasics\Cache\DeadlockRetryingDatabaseStore;

/*
 * Deadlocks are simulated here: DeadlockRetryingDatabaseStoreConcurrencyTest proves the real race.
 */
beforeEach(function (): void {
    Sleep::fake();
    Schema::dropIfExists('cache');
    createCacheTable();
    $this->connection = DB::connection();
    $this->store = new DeadlockRetryingDatabaseStore($this->connection, 'cache');
    $this->limiter = new RateLimiter(new Repository($this->store));
});

afterEach(function (): void {
    Schema::dropIfExists('cache');
});

/** Fail the next statements that start with `$statementStart` and return the counter of failures. */
function failCacheStatements(Connection $connection, string $statementStart, int $times = PHP_INT_MAX, string $state = '40001', string $message = 'Simulated failure', ?Closure $beforeFailure = null): object
{
    $failures = (object) ['count' => 0];

    $connection->beforeExecuting(static function (string $sql, array $bindings) use ($failures, $statementStart, $times, $state, $message, $beforeFailure): void {
        if ($failures->count < $times && str_starts_with($sql, $statementStart)) {
            $failures->count++;
            $beforeFailure?->__invoke();
            $failure = new PDOException($message);
            // PDO sets the SQLSTATE string, which the constructor does not accept.
            (new ReflectionProperty(Exception::class, 'code'))->setValue($failure, $state);

            throw new QueryException('testing', $sql, $bindings, $failure);
        }
    });

    return $failures;
}

it('backs the opt-in cache driver with the settings of the database driver', function (): void {
    config([
        'database.connections.cache_locks_elsewhere' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'cache.serializable_classes' => false,
        'cache.stores.limiter' => [
            'driver' => 'deadlock-retrying-database',
            'table' => 'cache',
            'prefix' => 'app:',
            'lock_connection' => 'cache_locks_elsewhere',
            'lock_table' => 'other_locks',
            'lock_lottery' => [1, 7],
            'lock_timeout' => 30,
        ],
    ]);
    $repository = Cache::store('limiter');
    $store = $repository->getStore();
    $repository->put('key', 'value', 60);

    expect($store)->toBeInstanceOf(DeadlockRetryingDatabaseStore::class)
        ->and($repository->getName())->toBe('limiter')
        ->and($store->getConnection())->toBe(DB::connection())
        ->and($store->getLockConnection())->toBe(DB::connection('cache_locks_elsewhere'))
        ->and(wiredProperty($store, 'lockTable'))->toBe('other_locks')
        ->and(wiredProperty($store, 'lockLottery'))->toBe([1, 7])
        ->and(wiredProperty($store, 'defaultLockTimeoutInSeconds'))->toBe(30)
        ->and(DB::table('cache')->pluck('key')->all())->toBe(['app:key']);

    if (property_exists(DatabaseStore::class, 'serializableClasses')) {
        expect(wiredProperty($store, 'serializableClasses'))->toBeFalse();
    }
});

it('leaves the database cache driver of Laravel alone', function (): void {
    config(['cache.stores.database' => ['driver' => 'database', 'table' => 'cache']]);

    expect(Cache::store('database')->getStore()::class)->toBe(DatabaseStore::class);
});

it('refuses to build on another store than the database store', function (): void {
    expect(fn (): DeadlockRetryingDatabaseStore => DeadlockRetryingDatabaseStore::fromDatabaseStore(new ArrayStore))
        ->toThrow(InvalidArgumentException::class, "The deadlock-retrying-database cache driver needs Laravel's own database cache driver.");
});

it('counts an attempt once when its writes are deadlock victims', function (string $statementStart, int $attempts): void {
    if ($statementStart === 'update') {
        $this->limiter->hit('client');
    }

    $failures = failCacheStatements($this->connection, $statementStart, times: 2);
    $this->limiter->hit('client');

    expect($failures->count)->toBe(2)
        ->and($this->limiter->attempts('client'))->toBe($attempts);
    Sleep::assertSleptTimes(2);
})->with([['insert', 1], ['update', 2]]);

it('retries every kind of write', function (string $statementStart, Closure $write, bool $isKept): void {
    $this->store->put('kept', 1, 60);
    $this->store->put('expired', 1, -10);
    $failures = failCacheStatements($this->connection, $statementStart, times: 1);
    $write($this->store);

    expect($failures->count)->toBe(1)
        ->and(DB::table('cache')->where('key', 'kept')->exists())->toBe($isKept)
        ->and(DB::table('cache')->where('key', 'new')->exists())->toBe($statementStart === 'insert');
})->with([
    'put' => ['insert', fn (DeadlockRetryingDatabaseStore $store): bool => $store->put('new', 1, 60), true],
    'add' => ['insert', fn (DeadlockRetryingDatabaseStore $store): bool => $store->add('new', 1, 60), true],
    'forget' => ['delete', fn (DeadlockRetryingDatabaseStore $store): bool => $store->forget('kept'), false],
    'read of an expired key' => ['delete', fn (DeadlockRetryingDatabaseStore $store): mixed => $store->get('expired'), true],
]);

it('forgets an expired key under the prefix of the store', function (): void {
    $store = new DeadlockRetryingDatabaseStore($this->connection, 'cache', 'app:');
    $store->put('expired', 1, -10);
    $store->forgetIfExpired('expired');

    expect(DB::table('cache')->count())->toBe(0);
});

it('recognises the deadlocks of every engine', function (string $state, string $message): void {
    $failures = failCacheStatements($this->connection, 'insert', times: 1, state: $state, message: $message);

    expect($this->store->add('client', 1, 60))->toBeTrue()
        ->and($failures->count)->toBe(1);
})->with([
    'MySQL and MariaDB' => ['40001', 'Deadlock found when trying to get lock; try restarting transaction'],
    'PostgreSQL in another language' => ['40P01', 'ERRORE: rilevato un deadlock'],
    'SQLite' => ['HY000', 'General error: 5 database is locked'],
]);

it('throws instead of letting the attempt through when the deadlock persists', function (): void {
    $failures = failCacheStatements($this->connection, 'insert');

    expect(fn (): int => $this->limiter->hit('client'))->toThrow(QueryException::class)
        ->and($failures->count)->toBe(20);

    // Growing random pauses: 1 to 10 ms, times the number of the failed attempt.
    $attempt = 0;
    Sleep::assertSlept(static function (CarbonInterval $pause) use (&$attempt): bool {
        $attempt++;

        return $pause->totalMicroseconds >= 1_000 * $attempt && $pause->totalMicroseconds <= 10_000 * $attempt;
    }, 19);
});

it('does not wait again when a write already waited out a lock timeout', function (int $milliseconds, int $attempts): void {
    $this->freezeTime();
    $failures = failCacheStatements($this->connection, 'insert', beforeFailure: fn () => $this->travel($milliseconds)->milliseconds());

    expect(fn (): bool => $this->store->put('client', 1, 60))->toThrow(QueryException::class)
        ->and($failures->count)->toBe($attempts);
})->with(['at the limit' => [5_000, 1], 'just below the limit' => [4_999, 2]]);

it('does not retry another database error', function (): void {
    $failures = failCacheStatements($this->connection, 'insert', state: '42000');

    expect(fn (): int => $this->limiter->hit('client'))->toThrow(QueryException::class)
        ->and($failures->count)->toBe(1);
});

it('leaves a deadlock inside a transaction to the owner of that transaction', function (): void {
    $failures = failCacheStatements($this->connection, 'insert');

    expect(fn (): mixed => $this->connection->transaction(fn (): bool => $this->store->add('client', 1, 60)))->toThrow(QueryException::class)
        ->and($failures->count)->toBe(1);
});
