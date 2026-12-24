<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\HttpBasics\Erasure\HttpBasicsEraser;
use Qiick\HttpBasics\Events\SubjectErasedEvent;
use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;
use Qiick\HttpBasics\Idempotency\SealedKeyMarker;

/** The eraser commits after this many rows. */
const ERASURE_BATCH_SIZE = 250;

beforeEach(function (): void {
    Schema::dropIfExists('idempotency_records');
    /** @var Migration $migration */
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_22_000001_create_idempotency_records_table.php';
    $migration->up();
    Event::fake([SubjectErasedEvent::class]);

    $this->cache = new class extends ArrayStore
    {
        /** @var list<int> */
        public array $readSizes = [];

        public function many(array $keys): array
        {
            $this->readSizes[] = count($keys);

            return parent::many($keys);
        }
    };
    $this->eraser = new HttpBasicsEraser(app(Dispatcher::class), $this->cache, 'array', 'idempotency_records', DB::connection());
});

afterEach(function (): void {
    DB::purge();
});

/** @return string the cache key of the seal of the record at this position */
function batchedErasureSealKey(int $position): string
{
    return (string) SealedKeyMarker::key('user:123456', IdempotencyScopeData::keyHash("key-{$position}"));
}

function insertBatchedErasureRecords(int $count): void
{
    $rows = [];

    for ($position = 1; $position <= $count; $position++) {
        $rows[] = [
            'public_id' => (string) Str::uuid7(),
            'bucket' => 'user:123456',
            'user_id' => '123456',
            'key_hash' => IdempotencyScopeData::keyHash("key-{$position}"),
            'key_format' => 'sf-string',
            'method' => 'POST',
            'path' => '/api/items',
            'fingerprint' => 'fingerprint',
            'lease' => 'lease',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
            'expires_at' => '2026-01-02 00:00:00',
        ];
    }

    foreach (array_chunk($rows, 50) as $chunk) {
        DB::table('idempotency_records')->insert($chunk);
    }
}

it('keeps committed batches when a later one fails, and finishes them on the next run', function (): void {
    insertBatchedErasureRecords(ERASURE_BATCH_SIZE + 2);
    $this->cache->put(batchedErasureSealKey(1), true, 86400);
    $this->cache->put(batchedErasureSealKey(ERASURE_BATCH_SIZE + 1), true, 86400);
    $updates = 0;
    $isFailing = true;
    DB::connection()->beforeExecuting(function (string $query) use (&$updates, &$isFailing): void {
        // The second row of the second batch, so the batch has a write to roll back.
        if ($isFailing && str_starts_with($query, 'update') && ++$updates === ERASURE_BATCH_SIZE + 2) {
            throw new PDOException('person@example.test');
        }
    });

    expect(fn () => $this->eraser->erase('123456', (string) Str::uuid(), HttpBasicsEraser::DELETE))
        ->toThrow(RuntimeException::class, 'Failed to erase database idempotency records.')
        ->and(DB::table('idempotency_records')->whereNull('bucket')->count())->toBe(ERASURE_BATCH_SIZE)
        ->and(DB::connection()->transactionLevel())->toBe(0)
        ->and($this->cache->get(batchedErasureSealKey(1)))->toBeNull()
        ->and($this->cache->get(batchedErasureSealKey(ERASURE_BATCH_SIZE + 1)))->toBeTrue();
    Event::assertNotDispatched(SubjectErasedEvent::class);

    $isFailing = false;
    $report = $this->eraser->erase('123456', (string) Str::uuid(), HttpBasicsEraser::DELETE);

    expect($report->changed())->toBe(3)
        ->and($report->stores['idempotency_records']['deleted'])->toBe(2)
        ->and(DB::table('idempotency_records')->whereNotNull('bucket')->count())->toBe(0)
        ->and($this->cache->get(batchedErasureSealKey(ERASURE_BATCH_SIZE + 1)))->toBeNull();
    Event::assertDispatchedOnce(SubjectErasedEvent::class);
});

it('counts every batch in one report and event, as a dry run predicts', function (int $recordCount): void {
    insertBatchedErasureRecords($recordCount);
    $this->cache->put(batchedErasureSealKey(1), true, 86400);
    $this->cache->put(batchedErasureSealKey($recordCount), true, 86400);

    $dryRun = $this->eraser->erase('123456', (string) Str::uuid(), HttpBasicsEraser::DELETE, dryRun: true);
    Event::assertNotDispatched(SubjectErasedEvent::class);
    $report = $this->eraser->erase('123456', (string) Str::uuid(), HttpBasicsEraser::DELETE);

    expect($report->stores['idempotency_records']['deleted'])->toBe($recordCount)
        ->and($report->stores['cache:array']['deleted'])->toBe(2)
        ->and($dryRun->stores)->toBe($report->stores);
    Event::assertDispatchedOnce(SubjectErasedEvent::class);
    Event::assertDispatched(SubjectErasedEvent::class, static fn (SubjectErasedEvent $event): bool => $event->report === $report);
})->with([
    'exactly one batch' => [ERASURE_BATCH_SIZE],
    'two batches' => [ERASURE_BATCH_SIZE + 1],
]);

it('reads the seals of a batch together, within the DynamoDB limit of 100 keys', function (): void {
    insertBatchedErasureRecords(ERASURE_BATCH_SIZE);

    $this->eraser->erase('123456', (string) Str::uuid(), HttpBasicsEraser::DELETE);

    expect($this->cache->readSizes)->toBe([100, 100, 50]);
});

it('undoes every batch when the caller rolls its own transaction back', function (): void {
    insertBatchedErasureRecords(ERASURE_BATCH_SIZE + 1);
    $this->cache->put(batchedErasureSealKey(1), true, 86400);

    DB::beginTransaction();
    $this->eraser->erase('123456', (string) Str::uuid(), HttpBasicsEraser::DELETE);
    DB::rollBack();

    expect(DB::table('idempotency_records')->whereNull('bucket')->count())->toBe(0)
        ->and($this->cache->get(batchedErasureSealKey(1)))->toBeTrue();
    Event::assertNotDispatched(SubjectErasedEvent::class);
});

it('finishes on its own connection while the caller has a transaction open on another one', function (): void {
    insertBatchedErasureRecords(1);
    $this->cache->put(batchedErasureSealKey(1), true, 86400);
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

    DB::connection('other')->beginTransaction();
    $this->eraser->erase('123456', (string) Str::uuid(), HttpBasicsEraser::DELETE);
    DB::connection('other')->rollBack();

    expect($this->cache->get(batchedErasureSealKey(1)))->toBeNull();
    Event::assertDispatchedOnce(SubjectErasedEvent::class);
});
