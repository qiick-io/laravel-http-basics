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
use Qiick\HttpBasics\Laravel\HttpBasicsServiceProvider;
use Qiick\HttpBasics\Testing\InMemoryIdempotencyStore;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Symfony\Component\VarDumper\VarDumper;

it('redacts native idempotency dumps and keeps the configured secret and fake records opaque', function (): void {
    $scope = new IdempotencyScopeData('bucket', 'POST', '/items');
    $store = new InMemoryIdempotencyStore;
    $now = new DateTimeImmutable;
    $claim = $store->claim($scope, 'fixture-idempotency-key', 'fp', $now, idempotencyContext());
    $response = new ReplayableResponseData(status: 201, headers: ['X-Token' => 'fixture-header-secret'], body: 'fixture-body-secret');
    $store->complete($claim, $response, $now);

    $replayedClaim = $store->claim($scope, $claim->key, 'fp', $now, idempotencyContext());
    expect(isset($claim->key, $claim->lease, $response->headers, $response->body))->toBeTrue()
        ->and(isset($replayedClaim->lease))->toBeFalse()
        ->and($claim->key)->toBe('fixture-idempotency-key')
        ->and($replayedClaim->replay)->toBe($response)
        ->and($claim->__debugInfo())->toBe(['outcome' => ClaimOutcomeEnum::New, 'scope' => $scope])
        ->and($response->__debugInfo())->toBe(['status' => 201]);

    $anonymousSecret = 'fixture-anonymous-secret-for-diagnostics';
    config(['http-basics.idempotency.anonymous.secret' => $anonymousSecret]);
    $opaqueObjects = [$store, app(AnonymousBucketResolver::class)];
    $objects = [$claim, $replayedClaim, $response, ...$opaqueObjects];
    ob_start();
    var_dump($objects);
    $nativeDump = ob_get_clean();
    $dumps = [
        $nativeDump,
        print_r($objects, true),
        var_export($opaqueObjects, true),
        (new CliDumper)->dump((new VarCloner)->cloneVar($objects), true),
    ];

    foreach ($dumps as $dump) {
        expect($dump)->toContain('InMemoryIdempotencyStore', 'AnonymousBucketResolver');

        foreach ([$claim->key, $claim->lease, $response->headers['X-Token'], $response->body, $anonymousSecret] as $secret) {
            expect($dump)->not->toContain($secret);
        }
    }
});

it('redacts dump output when the handler already has a cloner at provider registration', function (): void {
    $claim = new IdempotencyClaimData(ClaimOutcomeEnum::New, null, 'dump-lease-fixture', new IdempotencyScopeData('bucket', 'POST', '/items'), 'dump-key-fixture');
    $response = new ReplayableResponseData(201, ['X-Token' => 'dump-header-fixture'], 'dump-body-fixture');
    $cloner = new VarCloner([]);
    $dumper = new CliDumper;
    $previous = VarDumper::setHandler(static function (mixed $value) use ($cloner, $dumper): void {
        echo $dumper->dump($cloner->cloneVar($value), true);
    });

    ob_start();

    try {
        (new HttpBasicsServiceProvider($this->app))->register();
        dump([$claim, $response]);
    } finally {
        $output = ob_get_clean();
        VarDumper::setHandler($previous);
    }

    expect($output)->toContain('IdempotencyClaimData', 'ReplayableResponseData', '201');

    foreach ([$claim->key, $claim->lease, $response->headers['X-Token'], $response->body] as $secret) {
        expect($output)->not->toContain($secret);
    }
});

it('preserves public idempotency fields while redacting JSON and refusing native serialization', function (): void {
    $scope = new IdempotencyScopeData('bucket', 'POST', '/items');
    $store = new InMemoryIdempotencyStore;
    $now = new DateTimeImmutable;
    $claim = $store->claim($scope, 'fixture-key', 'fp', $now, idempotencyContext());
    $response = new ReplayableResponseData(201, ['X-Token' => 'fixture-header'], 'fixture-body');
    $store->complete($claim, $response, $now);
    $replayedClaim = $store->claim($scope, $claim->key, 'fp', $now, idempotencyContext());

    $responseFields = ['status' => 201, 'headers' => ['X-Token' => 'fixture-header'], 'body' => 'fixture-body'];
    expect(get_object_vars($response))->toBe($responseFields)
        ->and((array) $claim)->toBe([
            'outcome' => ClaimOutcomeEnum::New,
            'replay' => null,
            'lease' => $claim->lease,
            'scope' => $scope,
            'key' => 'fixture-key',
        ])
        ->and(json_decode(json_encode($claim, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'outcome' => ClaimOutcomeEnum::New->value,
            'scope' => ['bucket' => 'bucket', 'method' => 'POST', 'path' => '/items'],
        ])->and(json_decode(json_encode($replayedClaim, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'outcome' => ClaimOutcomeEnum::Replay->value,
            'scope' => ['bucket' => 'bucket', 'method' => 'POST', 'path' => '/items'],
        ])->and(json_encode($response, JSON_THROW_ON_ERROR))->toBe('{"status":201}')
        ->and(json_encode($store, JSON_THROW_ON_ERROR))->toBe('{}');

    expect(fn () => serialize($claim))->toThrow(LogicException::class, 'Idempotency claims cannot be serialized.')
        ->and(fn () => serialize($response))->toThrow(LogicException::class, 'Replayable responses cannot be serialized.')
        ->and(fn () => serialize($store))->toThrow(Exception::class, "Serialization of 'SensitiveParameterValue' is not allowed");
});

it('redacts sensitive constructor and store arguments in exception traces', function (): void {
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

        $claim = new IdempotencyClaimData(ClaimOutcomeEnum::New, null, 'fixture-lease', new IdempotencyScopeData('bucket', 'POST', '/items'), 'fixture-key');
        $response = new ReplayableResponseData(201, ['X-Token' => 'fixture-header'], 'fixture-body');

        try {
            (new InMemoryIdempotencyStore)->complete($claim, $response, 'invalid time');
            $this->fail('Expected the store argument type check to fail.');
        } catch (TypeError $exception) {
            $arguments = $exception->getTrace()[0]['args'];
            expect($arguments[0])->toBeInstanceOf(SensitiveParameterValue::class)
                ->and($arguments[1])->toBeInstanceOf(SensitiveParameterValue::class)
                ->and($arguments[2])->toBe('invalid time');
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
    expect($logged)->toContain('Failed to persist idempotent response; sealed unreplayable.', 'IdempotencyStoreException', '"status":201');

    foreach ([$claim->key, $claim->lease, $response->headers['X-Token'], $response->body] as $secret) {
        expect($logged)->not->toContain($secret);
    }
});
