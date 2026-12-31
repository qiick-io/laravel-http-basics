<?php

declare(strict_types=1);

/*
 * Every binding of HttpBasicsServiceProvider reads its own config key and passes
 * it to the right constructor argument; every boot check refuses its bad value.
 */

use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Qiick\HttpBasics\Contracts\AllowedOriginsResolverContract;
use Qiick\HttpBasics\Contracts\DefaultLocaleResolverContract;
use Qiick\HttpBasics\Contracts\IdempotencyErrorRendererContract;
use Qiick\HttpBasics\Contracts\IdempotencyStoreContract;
use Qiick\HttpBasics\Contracts\MalwareScannerContract;
use Qiick\HttpBasics\Contracts\ProblemInstanceResolverContract;
use Qiick\HttpBasics\Contracts\SupportedLocalesContract;
use Qiick\HttpBasics\Contracts\TrustedProxyDetectorContract;
use Qiick\HttpBasics\Contracts\UploadPolicyResolverContract;
use Qiick\HttpBasics\Erasure\HttpBasicsEraser;
use Qiick\HttpBasics\Errors\ExceptionErrorCodeAugmenter;
use Qiick\HttpBasics\Errors\JsonErrorRenderer;
use Qiick\HttpBasics\Errors\ProblemDetailsErrorRenderer;
use Qiick\HttpBasics\Idempotency\AnonymousBucketResolver;
use Qiick\HttpBasics\Idempotency\CacheIdempotencyStore;
use Qiick\HttpBasics\Idempotency\DatabaseIdempotencyStore;
use Qiick\HttpBasics\Idempotency\Fingerprinter;
use Qiick\HttpBasics\Idempotency\HandleIdempotencyMiddleware;
use Qiick\HttpBasics\Idempotency\IdempotencyKeyFormatEnum;
use Qiick\HttpBasics\Idempotency\IdempotencyKeyValidator;
use Qiick\HttpBasics\Idempotency\ReplayHeaderSanitizer;
use Qiick\HttpBasics\Laravel\HttpBasicsServiceProvider;
use Qiick\HttpBasics\Locale\ApiRouteClassifier;
use Qiick\HttpBasics\Locale\LocaleNegotiator;
use Qiick\HttpBasics\RequestId\RequestIdAcceptFromEnum;
use Qiick\HttpBasics\RequestId\RequestIdPropagator;
use Qiick\HttpBasics\RequestId\RequestIdResolver;
use Qiick\HttpBasics\Security\CspModeEnum;
use Qiick\HttpBasics\Security\SecurityHeaderBuilder;
use Qiick\HttpBasics\Security\SecurityHeadersPolicyData;
use Qiick\HttpBasics\Uploads\FileNameSanitizer;
use Qiick\HttpBasics\Uploads\HardFloor;
use Qiick\HttpBasics\Uploads\ScanResultEnum;
use Qiick\HttpBasics\Uploads\UploadValidator;

it('wires the request-id services from config', function (): void {
    config([
        'http-basics.request_id.trust_wildcard_proxies' => true,
        'http-basics.request_id.accept_from' => 'never',
        'http-basics.request_id.hidden_context_keys' => ['a.key', ''],
        'http-basics.request_id.accept_pattern' => '/\A[a-z]{8}\z/',
        'http-basics.request_id.outbound.allowed_hosts' => ['api.test'],
    ]);
    $resolver = app(RequestIdResolver::class);

    expect(wiredProperty(app(TrustedProxyDetectorContract::class), 'shouldTrustWildcardProxies'))->toBeTrue()
        ->and(wiredProperty($resolver, 'acceptFrom'))->toBe(RequestIdAcceptFromEnum::Never)
        ->and(wiredProperty($resolver, 'hiddenContextKeys'))->toBe(['a.key'])
        ->and(wiredProperty($resolver, 'acceptPattern'))->toBe('/\A[a-z]{8}\z/')
        ->and(wiredProperty($resolver, 'provenanceContextKey'))->toBe('http_basics.request_id_source')
        ->and(wiredProperty($resolver, 'proxies'))->toBe(app(TrustedProxyDetectorContract::class))
        ->and(wiredProperty(app(RequestIdPropagator::class), 'allowedHosts'))->toBe(['api.test'])
        ->and(wiredProperty(app(RequestIdPropagator::class), 'resolver'))->toBe($resolver);
});

it('refuses an unknown accept_from', function (mixed $acceptFrom): void {
    config(['http-basics.request_id.accept_from' => $acceptFrom]);

    expect(fn () => app(RequestIdResolver::class))
        ->toThrow(InvalidArgumentException::class, 'http-basics.request_id.accept_from must be trusted_proxy, any, or never.');
})->with(['unknown' => ['sometimes'], 'not a string' => [['never']]]);

it('wires locale negotiation from config', function (): void {
    config([
        'http-basics.locale.supported' => ['it', 'en'],
        'http-basics.api_routes' => ['v1/*'],
        'http-basics.locale.cookie' => 'lang',
        'http-basics.locale.fallback' => 'it',
        'http-basics.locale.max_header_bytes' => 512,
        'http-basics.locale.max_languages' => 5,
        'app.locale' => 'it',
    ]);
    $negotiator = app(LocaleNegotiator::class);

    expect(wiredProperty(app(SupportedLocalesContract::class), 'locales'))->toBe(['it', 'en'])
        ->and(wiredProperty(app(DefaultLocaleResolverContract::class), 'locale'))->toBe('it')
        ->and(wiredProperty(app(ApiRouteClassifier::class), 'patterns'))->toBe(['v1/*'])
        ->and(wiredProperty($negotiator, 'supported'))->toBe(app(SupportedLocalesContract::class))
        ->and(wiredProperty($negotiator, 'default'))->toBe(app(DefaultLocaleResolverContract::class))
        ->and(wiredProperty($negotiator, 'apiRoutes'))->toBe(app(ApiRouteClassifier::class))
        ->and(wiredProperty($negotiator, 'cookieName'))->toBe('lang')
        ->and(wiredProperty($negotiator, 'fallbackLocale'))->toBe('it')
        ->and(wiredProperty($negotiator, 'maxHeaderBytes'))->toBe(512)
        ->and(wiredProperty($negotiator, 'maxLanguages'))->toBe(5);
});

it('falls back to the app locales, once each, when no locale list is configured', function (mixed $appLocale, mixed $fallbackLocale, array $expected): void {
    config(['http-basics.locale.supported' => [], 'app.locale' => $appLocale, 'app.fallback_locale' => $fallbackLocale]);

    expect(wiredProperty(app(SupportedLocalesContract::class), 'locales'))->toBe($expected);
})->with([
    'two locales' => ['it', 'en', ['it', 'en']],
    'the same locale twice' => ['en', 'en', ['en']],
    'unusable values' => ['', null, []],
    'an unusable app locale' => ['', 'en', ['en']],
]);

it('keeps the first of each repeated anonymous component, as a list', function (): void {
    config(['http-basics.idempotency.anonymous.components' => ['ip', 'ip', 'route']]);

    expect(wiredProperty(app(AnonymousBucketResolver::class), 'components'))->toBe(['ip', 'route']);
});

it('defaults to en when the app locale is unusable', function (mixed $appLocale): void {
    config(['app.locale' => $appLocale]);

    expect(wiredProperty(app(DefaultLocaleResolverContract::class), 'locale'))->toBe('en');
})->with(['', null]);

it('wires the security headers policy from config', function (): void {
    config([
        'http-basics.security.x_frame_options' => 'SAMEORIGIN',
        'http-basics.security.referrer_policy' => 'no-referrer',
        'http-basics.security.permissions_policy' => 'camera=()',
        'http-basics.security.csp.mode' => 'both',
        'http-basics.security.csp.policy' => " default-src 'none' ",
        'http-basics.security.csp.report_only_policy' => "script-src 'self'",
        'http-basics.security.csp.report_uri' => 'https://report.test',
        'http-basics.security.hsts.max_age_seconds' => '600',
        'http-basics.security.hsts.include_subdomains' => true,
        'http-basics.security.hsts.preload' => true,
        'http-basics.security.baseline_on_api_routes' => false,
        'http-basics.api_routes' => ['v1/*'],
    ]);

    expect(app(SecurityHeadersPolicyData::class))->toEqual(new SecurityHeadersPolicyData(
        xFrameOptions: 'SAMEORIGIN',
        referrerPolicy: 'no-referrer',
        permissionsPolicy: 'camera=()',
        cspMode: CspModeEnum::Both,
        csp: "default-src 'none'",
        cspReportOnly: "script-src 'self'",
        cspReportUri: 'https://report.test',
        hstsMaxAgeSeconds: 600,
        shouldIncludeHstsSubdomains: true,
        shouldPreloadHsts: true,
        shouldApplyBaselineOnApiRoutes: false,
        apiRoutePatterns: ['v1/*'],
    ));
});

it('refuses an unknown CSP mode', function (mixed $mode): void {
    config(['http-basics.security.csp.mode' => $mode]);

    expect(fn () => app(SecurityHeadersPolicyData::class))
        ->toThrow(InvalidArgumentException::class, 'http-basics.security.csp.mode must be enforce, report-only, or both.');
})->with(['unknown' => ['loud'], 'null' => [null]]);

it('wires the idempotency helpers from config', function (): void {
    config([
        'http-basics.idempotency.key_format' => 'sf-string',
        'http-basics.idempotency.max_key_length' => 64,
        'http-basics.idempotency.anonymous.secret' => '  untrimmed-secret  ',
        'http-basics.idempotency.anonymous.components' => ['route', 'ip', 'route'],
        'http-basics.idempotency.replay_headers' => ['Content-Type'],
        'http-basics.idempotency.denied_replay_headers' => ['X-Secret'],
        'http-basics.idempotency.documentation_url' => 'https://docs.test',
        'http-basics.uploads.contexts' => ['files' => ['max_bytes' => 10]],
        'http-basics.uploads.magic_signatures' => ['pdf' => ['25504446']],
    ]);

    $uploadPolicy = app(UploadPolicyResolverContract::class)->forContext('files');

    expect(wiredProperty(app(IdempotencyKeyValidator::class), 'format'))->toBe(IdempotencyKeyFormatEnum::SfString)
        ->and(wiredProperty(app(IdempotencyKeyValidator::class), 'maxLength'))->toBe(64)
        ->and(app(AnonymousBucketResolver::class)->bucket(Request::create('/items', 'POST')))
        ->toBe((new AnonymousBucketResolver('  untrimmed-secret  ', ['route', 'ip']))->bucket(Request::create('/items', 'POST')))
        ->and(wiredProperty(app(AnonymousBucketResolver::class), 'components'))->toBe(['route', 'ip'])
        ->and(wiredProperty(app(ReplayHeaderSanitizer::class), 'replayAllowlist'))->toBe(['Content-Type'])
        ->and(wiredProperty(app(ReplayHeaderSanitizer::class), 'deniedHeaders'))->toBe(['X-Secret'])
        ->and(wiredProperty(app(JsonErrorRenderer::class), 'documentationUrl'))->toBe('https://docs.test')
        ->and(wiredProperty(app(JsonErrorRenderer::class), 'translator'))->toBe(app('translator'))
        ->and($uploadPolicy->maxBytes())->toBe(10)
        ->and($uploadPolicy->magicSignatures())->toBe(['pdf' => ['25504446']]);
});

it('treats an unusable anonymous secret as empty and rejects unusable upload maps', function (): void {
    config(['http-basics.idempotency.anonymous.secret' => null]);

    expect(app(AnonymousBucketResolver::class)->bucket(Request::create('/items', 'POST')))
        ->toBe((new AnonymousBucketResolver('', wiredProperty(app(AnonymousBucketResolver::class), 'components')))->bucket(Request::create('/items', 'POST')));

    config(['http-basics.uploads.contexts' => 'files']);
    expect(fn () => app(UploadPolicyResolverContract::class))
        ->toThrow(InvalidArgumentException::class, 'http-basics.uploads.contexts');

    config(['http-basics.uploads.contexts' => [], 'http-basics.uploads.magic_signatures' => 'pdf']);
    expect(fn () => app(UploadPolicyResolverContract::class))
        ->toThrow(InvalidArgumentException::class, 'http-basics.uploads.magic_signatures');
});

it('picks the error renderer and the augmenter mode from errors.format', function (string $format, string $renderer, bool $hasProblemDetails): void {
    config(['http-basics.errors.format' => $format, 'http-basics.errors.problem_type_base_uri' => 'https://errors.test/']);

    expect(app(IdempotencyErrorRendererContract::class))->toBeInstanceOf($renderer)
        ->and(wiredProperty(app(ExceptionErrorCodeAugmenter::class), 'problemDetails') !== null)->toBe($hasProblemDetails)
        ->and(wiredProperty(app(ExceptionErrorCodeAugmenter::class), 'apiRoutes'))->toBe(app(ApiRouteClassifier::class))
        ->and(wiredProperty(app(ProblemDetailsErrorRenderer::class), 'problemTypeBaseUri'))->toBe('https://errors.test/')
        ->and(wiredProperty(app(ProblemDetailsErrorRenderer::class), 'fleet'))->toBe(app(JsonErrorRenderer::class))
        ->and(wiredProperty(app(ProblemDetailsErrorRenderer::class), 'translator'))->toBe(app('translator'))
        ->and(wiredProperty(app(ProblemDetailsErrorRenderer::class), 'instances'))->toBeNull();
})->with([
    'fleet' => ['fleet', JsonErrorRenderer::class, false],
    'problem details' => ['problem_details', ProblemDetailsErrorRenderer::class, true],
]);

it('hands the problem renderer a bound instance resolver', function (): void {
    $instances = new class implements ProblemInstanceResolverContract
    {
        public function instance(Request $request, string $errorCode): ?string
        {
            return null;
        }
    };
    app()->instance(ProblemInstanceResolverContract::class, $instances);

    expect(wiredProperty(app(ProblemDetailsErrorRenderer::class), 'instances'))->toBe($instances);
});

it('builds the cache store from config', function (): void {
    config([
        'http-basics.idempotency.store' => 'cache',
        'http-basics.idempotency.cache_store' => 'array',
        'http-basics.idempotency.ttl_seconds' => 100,
        'http-basics.idempotency.lock_ttl_seconds' => 20,
        'http-basics.idempotency.stale_after_seconds' => 10,
    ]);
    $store = app(IdempotencyStoreContract::class);

    expect($store)->toBeInstanceOf(CacheIdempotencyStore::class)
        ->and(wiredProperty($store, 'cache'))->toBe(cache()->store('array'))
        ->and(wiredProperty($store, 'ttlSeconds'))->toBe(100)
        ->and(wiredProperty($store, 'lockTtlSeconds'))->toBe(20)
        ->and(wiredProperty($store, 'staleAfterSeconds'))->toBe(10);
});

it('builds the database store from config and the fixed table', function (): void {
    config([
        'database.connections.idempotency' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'http-basics.idempotency.store' => 'database',
        'http-basics.idempotency.database.connection' => 'idempotency',
        'http-basics.idempotency.database.table' => 'idempotency_custom',
        'http-basics.idempotency.cache_store' => 'array',
        'http-basics.idempotency.ttl_seconds' => 100,
        'http-basics.idempotency.lock_ttl_seconds' => 20,
        'http-basics.idempotency.stale_after_seconds' => 10,
    ]);
    $store = app(IdempotencyStoreContract::class);

    expect($store)->toBeInstanceOf(DatabaseIdempotencyStore::class)
        ->and(wiredProperty($store, 'connection')->getName())->toBe('idempotency')
        ->and(wiredProperty($store, 'cache'))->toBe(cache()->store('array'))
        ->and(wiredProperty($store, 'table'))->toBe('idempotency_records')
        ->and(wiredProperty($store, 'ttlSeconds'))->toBe(100)
        ->and(wiredProperty($store, 'lockTtlSeconds'))->toBe(20)
        ->and(wiredProperty($store, 'staleAfterSeconds'))->toBe(10);
});

it('does not resolve the database twice for a database eraser', function (): void {
    config(['http-basics.idempotency.store' => 'database']);
    $databaseManager = $this->app->make('db');
    $resolutions = 0;
    $this->app->bind('db', function () use ($databaseManager, &$resolutions): mixed {
        $resolutions++;

        if ($resolutions > 1) {
            throw new RuntimeException('The eraser must use the same database connection only once.');
        }

        return $databaseManager;
    });

    $eraser = app(HttpBasicsEraser::class);

    expect($eraser)->toBeInstanceOf(HttpBasicsEraser::class)
        ->and($resolutions)->toBe(1)
        ->and(wiredProperty($eraser, 'cacheTransactionConnection'))->toBeNull();
});

it('wires the idempotency middleware from config', function (): void {
    config([
        'http-basics.idempotency.anonymous.enabled' => true,
        'http-basics.idempotency.anonymous.secret' => str_repeat('s', 32),
        'http-basics.idempotency.methods' => ['put'],
        'http-basics.idempotency.require_json' => false,
        'http-basics.idempotency.max_body_bytes' => 111,
        'http-basics.idempotency.max_response_bytes' => 222,
        'http-basics.idempotency.lock_ttl_seconds' => 33,
        'http-basics.idempotency.max_handler_seconds' => 22,
        'http-basics.idempotency.stale_after_seconds' => 44,
        'http-basics.idempotency.replay_header' => 'X-Replayed',
    ]);
    $middleware = app(HandleIdempotencyMiddleware::class);

    expect(wiredProperty($middleware, 'store'))->toBe(app(IdempotencyStoreContract::class))
        ->and(wiredProperty($middleware, 'keyValidator'))->toBe(app(IdempotencyKeyValidator::class))
        ->and(wiredProperty($middleware, 'anonymousBuckets'))->toBe(app(AnonymousBucketResolver::class))
        ->and(wiredProperty($middleware, 'isAnonymousEnabled'))->toBeTrue()
        ->and(wiredProperty($middleware, 'errorRenderer'))->toBe(app(IdempotencyErrorRendererContract::class))
        ->and(wiredProperty($middleware, 'headerSanitizer'))->toBe(app(ReplayHeaderSanitizer::class))
        ->and(wiredProperty($middleware, 'requestIds'))->toBe(app(RequestIdResolver::class))
        ->and(wiredProperty($middleware, 'apiRoutes'))->toBe(app(ApiRouteClassifier::class))
        ->and(wiredProperty($middleware, 'locale'))->toBe(app(LocaleNegotiator::class))
        ->and(wiredProperty($middleware, 'methods'))->toBe(['PUT'])
        ->and(wiredProperty($middleware, 'shouldRequireJson'))->toBeFalse()
        ->and(wiredProperty($middleware, 'maxBodyBytes'))->toBe(111)
        ->and(wiredProperty($middleware, 'maxResponseBytes'))->toBe(222)
        ->and(wiredProperty($middleware, 'defaultLockTtlSeconds'))->toBe(33)
        ->and(wiredProperty($middleware, 'defaultMaxHandlerSeconds'))->toBe(22)
        ->and(wiredProperty($middleware, 'staleAfterSeconds'))->toBe(44)
        ->and(wiredProperty($middleware, 'replayHeaderName'))->toBe('X-Replayed');
});

it('turns the replay header off when it is empty', function (): void {
    config(['http-basics.idempotency.replay_header' => '']);

    expect(wiredProperty(app(HandleIdempotencyMiddleware::class), 'replayHeaderName'))->toBeNull();
});

it('refuses idempotency config that cannot work, at boot', function (array $config, string $message): void {
    config($config);

    expect(fn () => bootProvider())->toThrow(InvalidArgumentException::class, $message);
})->with([
    'ttl zero' => [['http-basics.idempotency.ttl_seconds' => 0], 'http-basics.idempotency.ttl_seconds must be greater than 0.'],
    'body cap zero' => [['http-basics.idempotency.max_body_bytes' => 0], 'http-basics.idempotency.max_body_bytes must be greater than 0.'],
    'response cap zero' => [['http-basics.idempotency.max_response_bytes' => 0], 'http-basics.idempotency.max_response_bytes must be greater than 0.'],
    'ttl equal to lock' => [['http-basics.idempotency.ttl_seconds' => 60, 'http-basics.idempotency.lock_ttl_seconds' => 60], 'http-basics.idempotency.ttl_seconds must be greater than http-basics.idempotency.lock_ttl_seconds.'],
    'ttl below lock' => [['http-basics.idempotency.ttl_seconds' => 10, 'http-basics.idempotency.lock_ttl_seconds' => 60, 'http-basics.idempotency.max_handler_seconds' => 55], 'http-basics.idempotency.ttl_seconds must be greater than http-basics.idempotency.lock_ttl_seconds.'],
    'lock not above handler' => [['http-basics.idempotency.lock_ttl_seconds' => 30, 'http-basics.idempotency.max_handler_seconds' => 30], 'lock_ttl_seconds must be greater than max_handler_seconds.'],
    'unknown key format' => [['http-basics.idempotency.key_format' => 'ulid'], 'key_format must be uuid or sf-string.'],
    'key format not a string' => [['http-basics.idempotency.key_format' => ['uuid']], 'key_format must be uuid or sf-string.'],
    'unknown store' => [['http-basics.idempotency.store' => 'redis'], 'store must be cache or database.'],
    'anon secret too short' => [['http-basics.idempotency.anonymous.enabled' => true, 'http-basics.idempotency.anonymous.secret' => str_repeat('s', 31)], 'secret must be at least 32 bytes'],
    'anon secret missing' => [['http-basics.idempotency.anonymous.enabled' => true, 'http-basics.idempotency.anonymous.secret' => null], 'secret must be at least 32 bytes'],
    'anon unknown component' => [['http-basics.idempotency.anonymous.enabled' => true, 'http-basics.idempotency.anonymous.secret' => str_repeat('s', 32), 'http-basics.idempotency.anonymous.components' => ['ip', 'cookie']], 'may only contain ip, user_agent, and route.'],
    'anon no component' => [['http-basics.idempotency.anonymous.enabled' => true, 'http-basics.idempotency.anonymous.secret' => str_repeat('s', 32), 'http-basics.idempotency.anonymous.components' => ['']], 'must contain at least one valid component.'],
    'unknown error format' => [['http-basics.errors.format' => 'xml'], 'http-basics.errors.format must be fleet or problem_details.'],
    'migration loading not boolean' => [['http-basics.migrations.load' => 'false'], 'http-basics.migrations.load must be a boolean or null.'],
    'wildcard trust string false' => [['http-basics.request_id.trust_wildcard_proxies' => 'false'], 'http-basics.request_id.trust_wildcard_proxies must be a boolean.'],
    'locale header cap zero' => [['http-basics.locale.max_header_bytes' => 0], 'http-basics.locale.max_header_bytes must be greater than 0.'],
    'locale language cap zero' => [['http-basics.locale.max_languages' => 0], 'http-basics.locale.max_languages must be greater than 0.'],
    'frame options with a header break' => [['http-basics.security.x_frame_options' => "DENY\r\nX-Injected: yes"], 'http-basics.security.x_frame_options must not contain control characters.'],
    'csp report-uri directive injection' => [['http-basics.security.csp.report_uri' => 'https://example.test/r; script-src *'], 'http-basics.security.csp.report_uri must be a URI without control characters, semicolons, or commas.'],
    'csp report-uri policy-list injection' => [['http-basics.security.csp.report_uri' => 'https://example.test/r, default-src *'], 'http-basics.security.csp.report_uri must be a URI without control characters, semicolons, or commas.'],
    'replay header with a space' => [['http-basics.idempotency.replay_header' => 'Idempotent Replayed'], 'http-basics.idempotency.replay_header must be an HTTP header name.'],
    'replay header not a string' => [['http-basics.idempotency.replay_header' => 5], 'http-basics.idempotency.replay_header must be a string or null.'],
    'csp policy not a string' => [['http-basics.security.csp.policy' => ['default-src']], 'http-basics.security.csp.policy must be a string or null.'],
    'locale cap decimal string' => [['http-basics.locale.max_languages' => '12.9'], 'http-basics.locale.max_languages must be an integer.'],
    'locale cap scientific string' => [['http-basics.locale.max_languages' => '1e2'], 'http-basics.locale.max_languages must be an integer.'],
    'hsts max age float' => [['http-basics.security.hsts.max_age_seconds' => 31536000.9], 'http-basics.security.hsts.max_age_seconds must be an integer.'],
    'frame options not a string' => [['http-basics.security.x_frame_options' => ['DENY']], 'http-basics.security.x_frame_options must be a string.'],
    'problem type javascript URI' => [['http-basics.errors.problem_type_base_uri' => 'javascript:alert(1)'], 'http-basics.errors.problem_type_base_uri must be an absolute https URI'],
    'documentation javascript URI' => [['http-basics.idempotency.documentation_url' => 'javascript:alert(1)'], 'http-basics.idempotency.documentation_url must be an absolute https URI'],
    'documentation http URI outside local' => [['http-basics.idempotency.documentation_url' => 'http://docs.test'], 'http-basics.idempotency.documentation_url must be an absolute https URI'],
    'documentation URI not a string' => [['http-basics.idempotency.documentation_url' => ['https://docs.test']], 'http-basics.idempotency.documentation_url must be an absolute https URI, or an http URI when APP_ENV is local.'],
    'documentation URI with a control character' => [['http-basics.idempotency.documentation_url' => "https://docs.test/\x01"], 'http-basics.idempotency.documentation_url must be an absolute https URI'],
    'documentation relative URI' => [['http-basics.idempotency.documentation_url' => '/docs'], 'http-basics.idempotency.documentation_url must be an absolute https URI'],
    'documentation URI with userinfo' => [['http-basics.idempotency.documentation_url' => 'https://user:pass@docs.test'], 'http-basics.idempotency.documentation_url must be an absolute https URI'],
    'documentation URI with a user and no password' => [['http-basics.idempotency.documentation_url' => 'https://user@docs.test'], 'http-basics.idempotency.documentation_url must be an absolute https URI'],
    'documentation URI without a host' => [['http-basics.idempotency.documentation_url' => 'https:///docs'], 'http-basics.idempotency.documentation_url must be an absolute https URI'],
    'documentation URI with a space in the host' => [['http-basics.idempotency.documentation_url' => 'https://docs test'], 'http-basics.idempotency.documentation_url must be an absolute https URI'],
    'documentation URI with port 0' => [['http-basics.idempotency.documentation_url' => 'https://docs.test:0'], 'http-basics.idempotency.documentation_url must be an absolute https URI'],
    'documentation URI with a malformed percent escape' => [['http-basics.idempotency.documentation_url' => 'https://docs.test/%ZZ'], 'http-basics.idempotency.documentation_url must be an absolute https URI'],
    'documentation URI with a truncated percent escape' => [['http-basics.idempotency.documentation_url' => 'https://docs.test/%2'], 'http-basics.idempotency.documentation_url must be an absolute https URI'],
    'problem type URI with a malformed percent escape' => [['http-basics.errors.problem_type_base_uri' => 'https://errors.test/%ZZ'], 'http-basics.errors.problem_type_base_uri must be an absolute https URI'],
]);

it('refuses values that would silently switch a protection off', function (string $key, mixed $value, string $message): void {
    config([$key => $value]);

    expect(bootProvider(...))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'frame options browsers ignore' => ['http-basics.security.x_frame_options', 'ALLOWALL', 'http-basics.security.x_frame_options must be DENY or SAMEORIGIN.'],
    'API routes as a string' => ['http-basics.api_routes', '*', 'http-basics.api_routes must be a non-empty list of path patterns.'],
    'no API routes' => ['http-basics.api_routes', [], 'http-basics.api_routes must be a non-empty list of path patterns.'],
    'blank API route' => ['http-basics.api_routes', ['api/*', ''], 'http-basics.api_routes must be a non-empty list of path patterns.'],
    'API route of spaces only' => ['http-basics.api_routes', ['api/*', ' '], 'http-basics.api_routes must be a non-empty list of path patterns.'],
    'API route of another type' => ['http-basics.api_routes', ['api/*', 5], 'http-basics.api_routes must be a non-empty list of path patterns.'],
]);

it('refuses outbound hosts that can never match', function (mixed $allowedHosts): void {
    config(['http-basics.request_id.outbound.allowed_hosts' => $allowedHosts]);

    expect(bootProvider(...))->toThrow(InvalidArgumentException::class, 'http-basics.request_id.outbound.allowed_hosts must be a list of host or host:port entries');
})->with([
    'not a list' => ['api.test'],
    'entry of another type' => [['api.test', 5]],
    'partial wildcard' => [['api.test', '*.example.com']],
    'padded wildcard' => [[' *']],
    'scheme' => [['http://api.test']],
    'path' => [['api.test/v1']],
    'trailing dot' => [['api.test.']],
    'trailing dot before a port' => [['api.test.:443']],
    'port zero' => [['api.test:0']],
    'port out of range' => [['api.test:65536']],
    'port of a bracketed address out of range' => [['[::1]:65536']],
    'port without a number' => [['api.test:https']],
    'brackets around a name' => [['[api.test]']],
    'text around a host' => [["api.test\nother.test"]],
]);

it('accepts every outbound host form the propagator matches, and other harmless values', function (string $key, mixed $value): void {
    config([$key => $value]);

    expect(bootProvider(...))->not->toThrow(InvalidArgumentException::class);
})->with([
    'all hosts' => ['http-basics.request_id.outbound.allowed_hosts', ['*']],
    'hosts and ports' => ['http-basics.request_id.outbound.allowed_hosts', ['api.test', ' API.test:1 ', 'my_service:65535', '127.0.0.1:8080']],
    'IPv6 forms' => ['http-basics.request_id.outbound.allowed_hosts', ['::1', '[::1]', '[2001:db8::1]:443']],
    'blank host' => ['http-basics.request_id.outbound.allowed_hosts', ['']],
    'null hosts' => ['http-basics.request_id.outbound.allowed_hosts', null],
    'lower-case frame options' => ['http-basics.security.x_frame_options', 'sameorigin'],
    'blank frame options' => ['http-basics.security.x_frame_options', ''],
    'null API routes' => ['http-basics.api_routes', null],
    'API routes with other keys' => ['http-basics.api_routes', [2 => 'v1/*']],
]);

it('accepts documentation URIs that are padded, blank, or uppercase https', function (mixed $documentationUrl): void {
    config(['http-basics.idempotency.documentation_url' => $documentationUrl]);

    bootProvider();

    expect(true)->toBeTrue();
})->with([
    'padded https' => ['  https://docs.test  '],
    'blank' => ['   '],
    'uppercase scheme' => ['HTTPS://docs.test'],
    'valid percent escape' => ['https://docs.test/a%2Fb'],
]);

it('accepts an http documentation URI when the app environment is local', function (): void {
    config([
        'app.env' => 'local',
        'http-basics.idempotency.documentation_url' => 'http://docs.test',
        'http-basics.errors.problem_type_base_uri' => 'http://errors.test/',
    ]);

    bootProvider();

    expect(true)->toBeTrue();
});

it('accepts the smallest valid idempotency config, and skips anonymous checks when it is off', function (): void {
    config([
        // A record must outlive its lock, so prune never deletes a claim still in progress.
        'http-basics.idempotency.ttl_seconds' => 3,
        'http-basics.idempotency.max_body_bytes' => 1,
        'http-basics.idempotency.max_response_bytes' => 1,
        'http-basics.idempotency.lock_ttl_seconds' => 2,
        'http-basics.idempotency.max_handler_seconds' => 1,
        'http-basics.idempotency.anonymous.enabled' => false,
        'http-basics.idempotency.anonymous.secret' => 'short',
        'http-basics.idempotency.anonymous.components' => ['cookie'],
    ]);

    bootProvider();

    config(['http-basics.idempotency.anonymous.enabled' => true, 'http-basics.idempotency.anonymous.secret' => str_repeat('s', 32), 'http-basics.idempotency.anonymous.components' => ['ip']]);

    bootProvider();

    expect(true)->toBeTrue();
});

it('normalises the cors config at boot', function (): void {
    config(['cors' => ['paths' => ['api/*'], 'allowed_origins' => ['HTTPS://App.Example.com'], 'supports_credentials' => false]]);

    bootProvider();

    expect(config('cors.allowed_origins'))->toBe(['https://app.example.com']);
});

it('leaves a cors config that is not a list alone', function (): void {
    config(['cors' => 'off']);

    bootProvider();

    expect(config('cors'))->toBe('off');
});

it('registers the prune command and publishes the lang files', function (): void {
    expect(array_key_exists('http-basics:prune-idempotency', Artisan::all()))->toBeTrue()
        ->and(ServiceProvider::pathsToPublish(HttpBasicsServiceProvider::class, 'http-basics-lang'))
        ->toBe([dirname(__DIR__, 2).'/src/Laravel/../../lang' => app()->langPath('vendor/http-basics')]);
});

it('uses a product scanner binding instead of the null scanner', function (): void {
    $scanner = new class implements MalwareScannerContract
    {
        public function scanPath(string $absolutePath): ScanResultEnum
        {
            return ScanResultEnum::Clean;
        }
    };

    app()->instance(MalwareScannerContract::class, $scanner);
    app()->forgetInstance(UploadValidator::class);

    expect(app(MalwareScannerContract::class))->toBe($scanner)
        ->and(wiredProperty(app(UploadValidator::class), 'scanner'))->toBe($scanner);
});

it('refuses a cache store that is not an Illuminate repository', function (): void {
    $factory = Mockery::mock(Factory::class);
    $factory->shouldReceive('store')->andReturn(Mockery::mock(Repository::class));
    app()->instance(Factory::class, $factory);

    expect(fn () => app(IdempotencyStoreContract::class))
        ->toThrow(InvalidArgumentException::class, 'The idempotency cache store must be an Illuminate cache repository.');
});

it('shares one instance of each stateless service', function (string $service): void {
    expect(app($service))->toBe(app($service));
})->with([
    SecurityHeaderBuilder::class,
    HardFloor::class,
    FileNameSanitizer::class,
    UploadValidator::class,
    AllowedOriginsResolverContract::class,
    Fingerprinter::class,
]);
