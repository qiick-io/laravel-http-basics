<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Qiick\HttpBasics\Idempotency\AnonymousBucketResolver;
use Qiick\HttpBasics\Idempotency\ClaimOutcomeEnum;
use Qiick\HttpBasics\Idempotency\DatabaseIdempotencyStore;
use Qiick\HttpBasics\Idempotency\IdempotencyClaimData;
use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;
use Qiick\HttpBasics\Idempotency\IdempotencyStoreException;
use Qiick\HttpBasics\Idempotency\ReplayableResponseData;
use Qiick\HttpBasics\Testing\InMemoryIdempotencyStore;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

it('keeps idempotency secrets out of dumps while preserving direct property reads', function (): void {
    $scope = new IdempotencyScopeData('bucket', 'POST', '/items');
    $store = new InMemoryIdempotencyStore;
    $now = new DateTimeImmutable;
    $claim = $store->claim($scope, 'fixture-idempotency-key', 'fp', $now, idempotencyContext());
    $response = new ReplayableResponseData(status: 201, headers: ['X-Token' => 'fixture-header-secret'], body: 'fixture-body-secret');
    $store->complete($claim, $response, $now);

    $replayedClaim = $store->claim($scope, $claim->key, 'fp', $now, idempotencyContext());
    expect(isset($claim->key, $claim->lease, $response->headers, $response->body))->toBeTrue()
        ->and(property_exists($claim, 'lease'))->toBeTrue()
        ->and(property_exists($response, 'body'))->toBeTrue()
        ->and(isset($replayedClaim->lease))->toBeFalse()
        ->and($claim->key)->toBe('fixture-idempotency-key')
        ->and($replayedClaim->replay)->toBe($response)
        ->and($response->status)->toBe(201)
        ->and($response->headers)->toBe(['X-Token' => 'fixture-header-secret'])
        ->and($response->body)->toBe('fixture-body-secret')
        ->and(isset($claim->missing))->toBeFalse()
        ->and(isset($response->missing))->toBeFalse()
        ->and(fn () => $claim->missing)->toThrow(Error::class, 'Undefined idempotency claim property.')
        ->and(fn () => $response->missing)->toThrow(Error::class, 'Undefined replay response property.');

    $anonymousSecret = 'fixture-anonymous-secret-for-diagnostics';
    config(['http-basics.idempotency.anonymous.secret' => $anonymousSecret]);
    $objects = [$claim, $replayedClaim, $response, $store, app(AnonymousBucketResolver::class)];
    ob_start();
    var_dump($objects);
    $nativeDump = ob_get_clean();
    $dumper = new CliDumper;

    foreach ([$nativeDump, print_r($objects, true), var_export($objects, true), $dumper->dump((new VarCloner)->cloneVar($objects), true)] as $dump) {
        expect($dump)->toContain('201', 'AnonymousBucketResolver');

        foreach ([$claim->key, $claim->lease, $response->headers['X-Token'], $response->body, $anonymousSecret] as $secret) {
            expect($dump)->not->toContain($secret);
        }
    }
});

it('excludes idempotency secrets from JSON and refuses native serialization', function (): void {
    $scope = new IdempotencyScopeData('bucket', 'POST', '/items');
    $store = new InMemoryIdempotencyStore;
    $now = new DateTimeImmutable;
    $claim = $store->claim($scope, 'fixture-key', 'fp', $now, idempotencyContext());
    $response = new ReplayableResponseData(201, ['X-Token' => 'fixture-header'], 'fixture-body');
    $store->complete($claim, $response, $now);
    $replayedClaim = $store->claim($scope, $claim->key, 'fp', $now, idempotencyContext());

    expect(json_decode(json_encode($replayedClaim, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'outcome' => ClaimOutcomeEnum::Replay->value,
        'replay' => ['status' => 201],
        'scope' => ['bucket' => 'bucket', 'method' => 'POST', 'path' => '/items'],
    ])->and(json_encode($store, JSON_THROW_ON_ERROR))->toBe('{}');

    foreach ([$claim, $replayedClaim, $response, $store] as $object) {
        expect(fn () => serialize($object))->toThrow(Exception::class, "Serialization of 'SensitiveParameterValue' is not allowed");
    }
});

it('redacts sensitive constructor arguments in exception traces', function (): void {
    $previous = ini_set('zend.exception_ignore_args', '0');

    try {
        try {
            new ReplayableResponseData('invalid status', ['X-Token' => 'fixture-header'], 'fixture-body');
            $this->fail('Expected the constructor argument type check to fail.');
        } catch (TypeError $exception) {
            $arguments = $exception->getTrace()[0]['args'];
            expect($arguments[0])->toBe('invalid status')
                ->and($arguments[1])->toBeInstanceOf(SensitiveParameterValue::class)
                ->and($arguments[2])->toBeInstanceOf(SensitiveParameterValue::class);
        }

        try {
            new IdempotencyClaimData(ClaimOutcomeEnum::New, null, 'fixture-lease', 'invalid scope', 'fixture-key');
            $this->fail('Expected the constructor argument type check to fail.');
        } catch (TypeError $exception) {
            expect($exception->getTrace()[0]['args'][2])->toBeInstanceOf(SensitiveParameterValue::class)
                ->and($exception->getTrace()[0]['args'][4])->toBeInstanceOf(SensitiveParameterValue::class);
        }
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previous);
    }
});

it('keeps idempotency secrets out of logs even when a query failure includes the bindings', function (): void {
    $claim = new IdempotencyClaimData(
        outcome: ClaimOutcomeEnum::New,
        replay: null,
        lease: 'fixture-lease',
        scope: new IdempotencyScopeData('bucket', 'POST', '/items'),
        key: 'fixture-key',
    );
    $response = new ReplayableResponseData(201, ['X-Token' => 'fixture-header'], 'fixture-body');
    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('where')->andReturnSelf();
    $query->shouldReceive('update')->once()->withArgs(fn (array $columns): bool => $columns['body'] === $response->body)
        ->andThrow(new QueryException('fake', 'update records set body = ? where lease = ?', [$response->body, $claim->lease], new PDOException('fixture-header')));
    $query->shouldReceive('update')->once()->withArgs(fn (array $columns): bool => $columns['body'] === null)->andReturn(1);
    $connection = Mockery::mock(ConnectionInterface::class);
    $connection->shouldReceive('table')->with('records')->andReturn($query);
    $store = new DatabaseIdempotencyStore($connection, new Repository(new ArrayStore), 'records', 60, 30, 30);

    $handler = new TestHandler;
    $handler->setFormatter(new LineFormatter);
    $logger = new Logger('idempotency', [$handler]);

    try {
        $store->complete($claim, $response, new DateTimeImmutable);
        $this->fail('Expected the failed write to raise a store exception.');
    } catch (IdempotencyStoreException $exception) {
        $logger->error($exception->getMessage(), ['exception' => $exception, 'claim' => $claim, 'response' => $response]);
    }

    $logged = $handler->getRecords()[0]->formatted;
    expect($logged)->toContain('Failed to persist idempotent response; sealed unreplayable.', '"status":201');

    foreach ([$claim->key, $claim->lease, $response->headers['X-Token'], $response->body] as $secret) {
        expect($logged)->not->toContain($secret);
    }
});
