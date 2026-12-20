<?php

declare(strict_types=1);

/*
 * What a product's config does when a key is blank, null, invalid or missing.
 * Blank or null security headers fall back to the safe default, never to an
 * empty header or a per-request exception; a key missing from a block a product
 * published or wrote by hand takes the shipped default; a present but invalid
 * value fails at boot, not on the first request.
 */

use Illuminate\Support\Env;
use Qiick\HttpBasics\Contracts\IdempotencyErrorRendererContract;
use Qiick\HttpBasics\Contracts\IdempotencyStoreContract;
use Qiick\HttpBasics\Errors\JsonErrorRenderer;
use Qiick\HttpBasics\Idempotency\CacheIdempotencyStore;
use Qiick\HttpBasics\Idempotency\HandleIdempotencyMiddleware;
use Qiick\HttpBasics\Idempotency\IdempotencyKeyFormatEnum;
use Qiick\HttpBasics\Idempotency\IdempotencyKeyValidator;
use Qiick\HttpBasics\Idempotency\IdempotencyRecord;
use Qiick\HttpBasics\Locale\LocaleNegotiator;
use Qiick\HttpBasics\RequestId\RequestIdAcceptFromEnum;
use Qiick\HttpBasics\RequestId\RequestIdResolver;
use Qiick\HttpBasics\Security\CspModeEnum;
use Qiick\HttpBasics\Security\SecurityHeadersPolicyData;

/**
 * Sets an environment variable the way a `.env` line does, so a default that
 * re-reads the environment would see the same blank or `null` value.
 */
function setEnvironmentVariable(string $name, string $value): void
{
    putenv("{$name}={$value}");
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
}

function clearEnvironmentVariable(string $name): void
{
    putenv($name);
    unset($_ENV[$name], $_SERVER[$name]);
}

dataset('security header keys', [
    'x_frame_options' => ['HTTP_BASICS_X_FRAME_OPTIONS', 'x_frame_options', 'xFrameOptions', 'DENY'],
    'referrer_policy' => ['HTTP_BASICS_REFERRER_POLICY', 'referrer_policy', 'referrerPolicy', 'strict-origin-when-cross-origin'],
    'permissions_policy' => ['HTTP_BASICS_PERMISSIONS_POLICY', 'permissions_policy', 'permissionsPolicy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()'],
]);

it('keeps the safe security header when its env var is blank or null', function (string $environmentVariable, string $configKey, string $property, string $safeDefault): void {
    foreach (['', 'null'] as $environmentValue) {
        setEnvironmentVariable($environmentVariable, $environmentValue);

        try {
            config(["http-basics.security.{$configKey}" => Env::get($environmentVariable, 'unused')]);
            app()->forgetInstance(SecurityHeadersPolicyData::class);

            expect(app(SecurityHeadersPolicyData::class)->{$property})->toBe($safeDefault);
        } finally {
            clearEnvironmentVariable($environmentVariable);
        }
    }
})->with('security header keys');

it('keeps the fixed table and the shipped fallback locale when the env var is blank', function (): void {
    setEnvironmentVariable('APP_FALLBACK_LOCALE', '');

    try {
        config([
            'http-basics.idempotency.store' => 'database',
            'http-basics.locale.fallback' => '',
        ]);

        expect(wiredProperty(app(IdempotencyStoreContract::class), 'table'))->toBe('idempotency_records')
            ->and((new IdempotencyRecord)->getTable())->toBe('idempotency_records')
            ->and(wiredProperty(app(LocaleNegotiator::class), 'fallbackLocale'))->toBe('en');
    } finally {
        clearEnvironmentVariable('APP_FALLBACK_LOCALE');
    }
});

it('gives a security block published without its newer keys the shipped defaults', function (): void {
    config(['http-basics.security' => ['enabled' => true, 'csp' => ['policy' => "default-src 'self'"]]]);

    bootProvider();
    $policy = app(SecurityHeadersPolicyData::class);

    expect($policy->cspMode)->toBe(CspModeEnum::Enforce)
        ->and($policy->csp)->toBe("default-src 'self'")
        ->and($policy->xFrameOptions)->toBe('DENY')
        ->and($policy->referrerPolicy)->toBe('strict-origin-when-cross-origin')
        ->and($policy->hstsMaxAgeSeconds)->toBe(0)
        ->and($policy->shouldApplyBaselineOnApiRoutes)->toBeTrue();
});

it('ignores a published previous config key', function (): void {
    config([
        'http-basics.security.hsts.max_age' => 600,
        'http-basics.security.baseline_on_machine_doors' => false,
        'http-basics.locale.machine_doors' => ['api/v2'],
    ]);
    app()->forgetInstance(SecurityHeadersPolicyData::class);

    expect(app(SecurityHeadersPolicyData::class)->hstsMaxAgeSeconds)->toBe(0)
        ->and(app(SecurityHeadersPolicyData::class)->shouldApplyBaselineOnApiRoutes)->toBeTrue();
});

it('gives the other blocks published without their newer keys the shipped defaults', function (): void {
    config([
        'http-basics.request_id' => ['hidden_context_keys' => []],
        'http-basics.errors' => [],
        'http-basics.idempotency' => ['ttl_seconds' => 600],
    ]);

    bootProvider();

    expect(wiredProperty(app(RequestIdResolver::class), 'acceptFrom'))->toBe(RequestIdAcceptFromEnum::TrustedProxy)
        ->and(app(IdempotencyErrorRendererContract::class))->toBeInstanceOf(JsonErrorRenderer::class)
        ->and(app(IdempotencyStoreContract::class))->toBeInstanceOf(CacheIdempotencyStore::class)
        ->and(wiredProperty(app(IdempotencyKeyValidator::class), 'format'))->toBe(IdempotencyKeyFormatEnum::Uuid)
        ->and(wiredProperty(app(HandleIdempotencyMiddleware::class), 'replayHeaderName'))->toBe('Idempotent-Replayed');
});

it('turns the replay header off only when it is set blank or null', function (mixed $configured): void {
    config(['http-basics.idempotency.replay_header' => $configured]);

    expect(wiredProperty(app(HandleIdempotencyMiddleware::class), 'replayHeaderName'))->toBeNull();
})->with([
    'blank' => [''],
    'null' => [null],
]);

it('refuses an invalid csp mode or request-id source at boot', function (string $key, mixed $configured, string $message): void {
    config([$key => $configured]);

    expect(fn () => bootProvider())->toThrow(InvalidArgumentException::class, $message);
})->with([
    'csp mode' => ['http-basics.security.csp.mode', 'strict', 'http-basics.security.csp.mode must be enforce, report-only, or both.'],
    'csp mode off' => ['http-basics.security.csp.mode', 'off', 'http-basics.security.csp.mode must be enforce, report-only, or both.'],
    'csp mode null' => ['http-basics.security.csp.mode', null, 'http-basics.security.csp.mode must be enforce, report-only, or both.'],
    'accept from' => ['http-basics.request_id.accept_from', 'everyone', 'http-basics.request_id.accept_from must be trusted_proxy, any, or never.'],
]);

it('refuses anonymous components that are not a list at boot', function (): void {
    config([
        'http-basics.idempotency.anonymous.enabled' => true,
        'http-basics.idempotency.anonymous.secret' => str_repeat('s', 32),
        'http-basics.idempotency.anonymous.components' => 'ip',
    ]);

    expect(fn () => bootProvider())->toThrow(
        InvalidArgumentException::class,
        'http-basics.idempotency.anonymous.components must contain at least one valid component.',
    );
});

it('refuses an hsts max age that is not an integer', function (): void {
    config(['http-basics.security.hsts.max_age_seconds' => 31536000.9]);

    expect(fn () => app(SecurityHeadersPolicyData::class))
        ->toThrow(InvalidArgumentException::class, 'http-basics.security.hsts.max_age_seconds must be an integer.');
});

it('keeps a truncated integer env value for boot to refuse', function (): void {
    setEnvironmentVariable('HTTP_BASICS_LOCALE_MAX_LANGUAGES', '12.9');

    try {
        /** @var array<string, mixed> $shippedConfig */
        $shippedConfig = require __DIR__.'/../../config/http-basics.php';

        expect($shippedConfig['locale']['max_languages'])->toBe('12.9');

        config(['http-basics.locale.max_languages' => $shippedConfig['locale']['max_languages']]);

        expect(fn () => bootProvider())->toThrow(
            InvalidArgumentException::class,
            'http-basics.locale.max_languages must be an integer.',
        );
    } finally {
        clearEnvironmentVariable('HTTP_BASICS_LOCALE_MAX_LANGUAGES');
    }
});

it('reads the current env name for every renamed value', function (string $variable, string $key, mixed $expected): void {
    setEnvironmentVariable($variable, (string) $expected);

    try {
        /** @var array<string, mixed> $shippedConfig */
        $shippedConfig = require __DIR__.'/../../config/http-basics.php';

        expect(data_get($shippedConfig, $key))->toBe((string) $expected);
    } finally {
        clearEnvironmentVariable($variable);
    }
})->with([
    'idempotency TTL' => ['HTTP_BASICS_IDEMPOTENCY_TTL_SECONDS', 'idempotency.ttl_seconds', 600],
    'idempotency lock TTL' => ['HTTP_BASICS_IDEMPOTENCY_LOCK_TTL_SECONDS', 'idempotency.lock_ttl_seconds', 30],
    'idempotency handler budget' => ['HTTP_BASICS_IDEMPOTENCY_MAX_HANDLER_SECONDS', 'idempotency.max_handler_seconds', 25],
    'idempotency stale after' => ['HTTP_BASICS_IDEMPOTENCY_STALE_AFTER_SECONDS', 'idempotency.stale_after_seconds', 45],
]);

it('ignores a previous env name', function (string $variable, string $key, mixed $shippedDefault): void {
    setEnvironmentVariable($variable, 'false');

    try {
        /** @var array<string, mixed> $shippedConfig */
        $shippedConfig = require __DIR__.'/../../config/http-basics.php';

        expect(data_get($shippedConfig, $key))->toBe($shippedDefault);
    } finally {
        clearEnvironmentVariable($variable);
    }
})->with([
    'baseline on API routes' => ['HTTP_BASICS_BASELINE_ON_API', 'security.baseline_on_api_routes', true],
    'HSTS max age' => ['HTTP_BASICS_HSTS_MAX_AGE', 'security.hsts.max_age_seconds', 0],
    'idempotency TTL' => ['HTTP_BASICS_IDEMPOTENCY_TTL', 'idempotency.ttl_seconds', 86400],
    'idempotency lock TTL' => ['HTTP_BASICS_IDEMPOTENCY_LOCK_TTL', 'idempotency.lock_ttl_seconds', 60],
    'idempotency handler budget' => ['HTTP_BASICS_IDEMPOTENCY_MAX_HANDLER', 'idempotency.max_handler_seconds', 55],
    'idempotency stale after' => ['HTTP_BASICS_IDEMPOTENCY_STALE_AFTER', 'idempotency.stale_after_seconds', 60],
]);

it('does not publish a configurable idempotency table', function (): void {
    setEnvironmentVariable('HTTP_BASICS_IDEMPOTENCY_TABLE', 'idempotency_custom');

    try {
        /** @var array<string, mixed> $shippedConfig */
        $shippedConfig = require __DIR__.'/../../config/http-basics.php';

        expect($shippedConfig['idempotency']['database'])->toBe(['connection' => null, 'subject_model' => null]);
    } finally {
        clearEnvironmentVariable('HTTP_BASICS_IDEMPOTENCY_TABLE');
    }
});

it('gives the store and the record model the same trimmed connection', function (): void {
    config([
        'database.connections.records' => config('database.connections.testing') ?? ['driver' => 'sqlite', 'database' => ':memory:'],
        'http-basics.idempotency.store' => 'database',
        'http-basics.idempotency.database.connection' => ' records ',
    ]);

    expect(wiredProperty(app(IdempotencyStoreContract::class), 'connection')->getName())->toBe('records')
        ->and((new IdempotencyRecord)->getConnectionName())->toBe('records');
});

it('refuses an invalid request-id accept pattern at boot', function (mixed $pattern): void {
    config(['http-basics.request_id.accept_pattern' => $pattern]);

    expect(fn () => bootProvider())->toThrow(
        InvalidArgumentException::class,
        'http-basics.request_id.accept_pattern must be a valid pattern anchored with \A and \z.',
    );
})->with([
    'no anchors' => ['/[A-Za-z0-9]{8,128}/'],
    'start only' => ['/\A[A-Za-z0-9]{8,128}/'],
    'line anchors' => ['/^[A-Za-z0-9]{8,128}$/'],
    'not a pattern' => ['\A[A-Za-z0-9]{8,128}\z'],
    'non-string' => [['invalid']],
    'empty' => [''],
]);

it('accepts a valid whole-value request-id pattern at boot', function (string $pattern): void {
    config(['http-basics.request_id.accept_pattern' => $pattern]);

    bootProvider();

    expect(wiredProperty(app(RequestIdResolver::class), 'acceptPattern'))->toBe($pattern);
})->with([
    'single delimiter' => ['#\A[a-z0-9]{8,64}\z#i'],
    'paired delimiters' => ['{\A[a-z0-9]{8,64}\z}i'],
]);

it('uses config defaults despite former environment switches', function (string $variable, string $value, string $key, mixed $shippedDefault): void {
    setEnvironmentVariable($variable, $value);

    try {
        /** @var array<string, mixed> $shippedConfig */
        $shippedConfig = require __DIR__.'/../../config/http-basics.php';

        expect(data_get($shippedConfig, $key))->toBe($shippedDefault);
    } finally {
        clearEnvironmentVariable($variable);
    }
})->with([
    'CSP policy' => ['HTTP_BASICS_CSP', "default-src 'self'", 'security.csp.policy', null],
    'CSP report-only policy' => ['HTTP_BASICS_CSP_REPORT_ONLY', "default-src 'self'", 'security.csp.report_only_policy', null],
    'CSP report URI' => ['HTTP_BASICS_CSP_REPORT_URI', '/reports', 'security.csp.report_uri', null],
    'CSP profile' => ['HTTP_BASICS_CSP_PROFILE', 'strict', 'security.csp.profile', 'vite'],
    'CSP nonce' => ['HTTP_BASICS_CSP_NONCE', 'true', 'security.csp.nonce', false],
    'frame options' => ['HTTP_BASICS_X_FRAME_OPTIONS', 'SAMEORIGIN', 'security.x_frame_options', 'DENY'],
    'referrer policy' => ['HTTP_BASICS_REFERRER_POLICY', 'no-referrer', 'security.referrer_policy', 'strict-origin-when-cross-origin'],
    'permissions policy' => ['HTTP_BASICS_PERMISSIONS_POLICY', 'camera=(self)', 'security.permissions_policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()'],
    'HSTS duration' => ['HTTP_BASICS_HSTS_MAX_AGE_SECONDS', '31536000', 'security.hsts.max_age_seconds', 0],
    'HSTS subdomains' => ['HTTP_BASICS_HSTS_SUBDOMAINS', 'true', 'security.hsts.include_subdomains', false],
    'HSTS preload' => ['HTTP_BASICS_HSTS_PRELOAD', 'true', 'security.hsts.preload', false],
    'request ID source' => ['HTTP_BASICS_REQUEST_ID_ACCEPT_FROM', 'any', 'request_id.accept_from', 'trusted_proxy'],
    'wildcard proxy trust' => ['HTTP_BASICS_TRUST_WILDCARD_PROXIES', 'off', 'request_id.trust_wildcard_proxies', false],
    'error format' => ['HTTP_BASICS_ERROR_FORMAT', 'problem_details', 'errors.format', 'fleet'],
    'problem type base URI' => ['HTTP_BASICS_PROBLEM_TYPE_BASE_URI', 'https://example.test/problems', 'errors.problem_type_base_uri', null],
    'key format' => ['HTTP_BASICS_IDEMPOTENCY_KEY_FORMAT', 'sf-string', 'idempotency.key_format', 'uuid'],
    'replay header' => ['HTTP_BASICS_IDEMPOTENCY_REPLAY_HEADER', '', 'idempotency.replay_header', 'Idempotent-Replayed'],
    'anonymous idempotency' => ['HTTP_BASICS_IDEMPOTENCY_ANON_ENABLED', 'true', 'idempotency.anonymous.enabled', false],
    'anonymous bucket components' => ['HTTP_BASICS_IDEMPOTENCY_ANON_COMPONENTS', 'route', 'idempotency.anonymous.components', ['ip', 'user_agent', 'route']],
    'idempotency documentation URL' => ['HTTP_BASICS_IDEMPOTENCY_DOCS_URL', 'https://example.test/docs', 'idempotency.documentation_url', null],
    'CSP off' => ['HTTP_BASICS_CSP_MODE', 'off', 'security.csp.mode', 'enforce'],
    'CSP report-only' => ['HTTP_BASICS_CSP_MODE', 'report-only', 'security.csp.mode', 'enforce'],
    'API baseline off' => ['HTTP_BASICS_BASELINE_ON_API_ROUTES', 'false', 'security.baseline_on_api_routes', true],
]);
