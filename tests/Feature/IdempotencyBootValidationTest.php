<?php

declare(strict_types=1);

use Qiick\HttpBasics\Idempotency\HandleIdempotencyMiddleware;
use Qiick\HttpBasics\Laravel\HttpBasicsServiceProvider;

it('fails boot when anonymous idempotency is enabled without a long enough secret', function (): void {
    config()->set('http-basics.idempotency.anonymous.enabled', true);
    config()->set('http-basics.idempotency.anonymous.secret', 'short');

    /** @var HttpBasicsServiceProvider $provider */
    $provider = $this->app->getProvider(HttpBasicsServiceProvider::class);

    expect(fn () => $provider->boot())->toThrow(InvalidArgumentException::class);
});

it('requires the ip component at boot only when anonymous idempotency is enabled', function (): void {
    config([
        'http-basics.idempotency.anonymous.enabled' => false,
        'http-basics.idempotency.anonymous.secret' => str_repeat('s', 32),
        'http-basics.idempotency.anonymous.components' => ['route', 'user_agent'],
    ]);

    bootProvider();
    expect(app(HandleIdempotencyMiddleware::class))->toBeInstanceOf(HandleIdempotencyMiddleware::class);

    config(['http-basics.idempotency.anonymous.enabled' => true]);

    expect(bootProvider(...))->toThrow(InvalidArgumentException::class, 'http-basics.idempotency.anonymous.components must include ip');
});

it('fails boot when lock ttl is shorter than max handler seconds', function (): void {
    config()->set('http-basics.idempotency.lock_ttl_seconds', 10);
    config()->set('http-basics.idempotency.max_handler_seconds', 20);

    /** @var HttpBasicsServiceProvider $provider */
    $provider = $this->app->getProvider(HttpBasicsServiceProvider::class);

    expect(fn () => $provider->boot())->toThrow(InvalidArgumentException::class);
});

it('fails boot when lock ttl equals max handler seconds', function (): void {
    config()->set('http-basics.idempotency.lock_ttl_seconds', 30);
    config()->set('http-basics.idempotency.max_handler_seconds', 30);

    /** @var HttpBasicsServiceProvider $provider */
    $provider = $this->app->getProvider(HttpBasicsServiceProvider::class);

    expect(fn () => $provider->boot())->toThrow(InvalidArgumentException::class);
});

it('rejects retention beyond the erasure TTL limit', function (string $setting): void {
    config()->set('http-basics.idempotency.'.$setting, 86401);

    /** @var HttpBasicsServiceProvider $provider */
    $provider = $this->app->getProvider(HttpBasicsServiceProvider::class);

    expect(fn () => $provider->boot())->toThrow(InvalidArgumentException::class, 'must expire within 24 hours');
})->with(['ttl_seconds', 'lock_ttl_seconds']);

it('rejects zero or negative idempotency timings and key limits at boot', function (string $setting, int $value): void {
    config(['http-basics.idempotency.'.$setting => $value]);

    expect(bootProvider(...))->toThrow(InvalidArgumentException::class, "http-basics.idempotency.{$setting} must be greater than 0.");
})->with([
    'stale window' => ['stale_after_seconds', 0],
    'lock TTL' => ['lock_ttl_seconds', 0],
    'handler budget' => ['max_handler_seconds', -1],
    'key length' => ['max_key_length', 0],
]);

it('requires the stale window to cover the handler budget', function (): void {
    config(['http-basics.idempotency.stale_after_seconds' => 54]);

    expect(bootProvider(...))->toThrow(InvalidArgumentException::class, 'stale_after_seconds must be at least max_handler_seconds');

    config(['http-basics.idempotency.stale_after_seconds' => 55]);
    bootProvider();
});

it('refuses to infer ownership from an invalid explicit subject model', function (): void {
    config(['http-basics.idempotency.database.subject_model' => stdClass::class]);

    expect(bootProvider(...))->toThrow(InvalidArgumentException::class, 'subject_model must be an Authenticatable class or null');
});

it('refuses idempotency methods that cannot be applied or stored', function (mixed $methods): void {
    config(['http-basics.idempotency.methods' => $methods]);

    expect(fn () => bootProvider())->toThrow(InvalidArgumentException::class, 'http-basics.idempotency.methods');
})->with([
    'not an array' => ['POST'],
    'empty list' => [[]],
    'associative list' => [['post' => 'POST']],
    'non-string value' => [[false]],
    'space in token' => [['POST ']],
    'empty token' => [['']],
    'over column limit' => [[str_repeat('A', 17)]],
]);

it('accepts a method token that fills the schema column', function (): void {
    config(['http-basics.idempotency.methods' => [str_repeat('a', 16)]]);

    bootProvider();

    expect(wiredProperty(app(HandleIdempotencyMiddleware::class), 'methods'))
        ->toBe([str_repeat('A', 16)]);
});
