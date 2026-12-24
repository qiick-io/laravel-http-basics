<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Cache;

use Closure;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use InvalidArgumentException;

/**
 * @api Laravel's database cache store, with its writes sent again after a deadlock.
 * Select it with the `deadlock-retrying-database` cache driver.
 *
 * Rate limiters write here when the app caches in its database. When a window expires, parallel
 * requests all delete the old row and insert the new one: on InnoDB each `insert ignore` takes a
 * shared lock on the deleted row and then waits for an exclusive one, so all but one are rolled
 * back as deadlock victims. SQLite refuses a transaction that turns from reader into writer while
 * another process writes. Both expect the client to send the write again.
 *
 * The refused write was rolled back, so a retry never counts an attempt twice. A write that keeps
 * failing still throws: a rate limit never lets a request through because its store is busy.
 */
final class DeadlockRetryingDatabaseStore extends DatabaseStore
{
    use DetectsConcurrencyErrors;

    public const string DRIVER = 'deadlock-retrying-database';

    private const int MAXIMUM_ATTEMPTS = 20; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /** No new attempt after this long: a write that already waited out a lock timeout must not wait again. */
    private const int MAXIMUM_RETRY_MILLISECONDS = 5_000; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    private const int MINIMUM_DELAY_MICROSECONDS = 1_000; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    private const int MAXIMUM_DELAY_MICROSECONDS = 10_000; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /** Laravel recognises PostgreSQL deadlocks by their English message only. */
    private const string POSTGRES_DEADLOCK_STATE = '40P01';

    /** Take over the connections and settings of a store that Laravel configured. */
    public static function fromDatabaseStore(Store $store): self
    {
        if (! $store instanceof DatabaseStore) {
            throw new InvalidArgumentException('The '.self::DRIVER.' cache driver needs Laravel\'s own database cache driver.');
        }

        $retryingStore = new self(
            $store->connection,
            $store->table,
            $store->prefix,
            $store->lockTable,
            $store->lockLottery,
            $store->defaultLockTimeoutInSeconds,
            $store->serializableClasses ?? null,
        );

        $retryingStore->lockConnection = $store->lockConnection;

        return $retryingStore;
    }

    public function add($key, $value, $seconds)
    {
        return $this->retryDeadlock(fn (): bool => parent::add($key, $value, $seconds));
    }

    /** @param  array<array-key, mixed>  $values */
    public function putMany(array $values, $seconds)
    {
        return $this->retryDeadlock(fn (): bool => parent::putMany($values, $seconds));
    }

    protected function incrementOrDecrement($key, $value, Closure $callback)
    {
        return $this->retryDeadlock(fn () => parent::incrementOrDecrement($key, $value, $callback));
    }

    /** @param  array<array-key, string>  $keys */
    protected function forgetMany(array $keys)
    {
        return $this->retryDeadlock(fn (): bool => parent::forgetMany($keys));
    }

    /** @param  array<array-key, string>  $keys */
    protected function forgetManyIfExpired(array $keys, bool $prefixed = false)
    {
        return $this->retryDeadlock(fn (): bool => parent::forgetManyIfExpired($keys, $prefixed));
    }

    /**
     * Inside a caller's transaction the deadlock rolled that whole transaction back, so only its
     * owner can start it again.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @return TResult
     *
     * @throws QueryException when it is not a deadlock, or once the retries are used up
     */
    private function retryDeadlock(Closure $write): mixed
    {
        $isInsideTransaction = $this->connection->transactionLevel() > 0;
        $deadline = Carbon::now()->addMilliseconds(self::MAXIMUM_RETRY_MILLISECONDS);

        for ($attempt = 1; ; $attempt++) {
            try {
                return $write();
            } catch (QueryException $exception) {
                if ($isInsideTransaction || $attempt >= self::MAXIMUM_ATTEMPTS
                    || Carbon::now()->greaterThanOrEqualTo($deadline) || ! $this->isDeadlock($exception)) {
                    throw $exception;
                }

                // A random, growing pause, so the victims do not collide again.
                Sleep::usleep(random_int(self::MINIMUM_DELAY_MICROSECONDS, self::MAXIMUM_DELAY_MICROSECONDS) * $attempt);
            }
        }
    }

    private function isDeadlock(QueryException $exception): bool
    {
        return $exception->getCode() === self::POSTGRES_DEADLOCK_STATE || $this->causedByConcurrencyError($exception);
    }
}
