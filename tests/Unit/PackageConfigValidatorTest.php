<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Qiick\HttpBasics\Config\PackageConfig;
use Qiick\HttpBasics\Config\PackageConfigValidator;

/**
 * Every problem of the shipped config with some values changed.
 *
 * @param  array<string, mixed>  $overrides  dotted keys under http-basics.
 * @return list<string>
 */
function packageConfigProblems(array $overrides = [], string $environment = 'production'): array
{
    $config = new Repository(['app' => ['env' => $environment], 'http-basics' => require dirname(__DIR__, 2).'/config/http-basics.php']);

    foreach ($overrides as $key => $value) {
        $config->set('http-basics.'.$key, $value);
    }

    $problems = (new PackageConfigValidator($config, new PackageConfig($config)))->problems();

    return array_map(fn (InvalidArgumentException $problem): string => $problem->getMessage(), iterator_to_array($problems, false));
}

it('accepts the shipped config', function (): void {
    expect(packageConfigProblems())->toBe([]);
});

it('reports a value of the wrong type once, under its own key', function (string $key, mixed $value, string $expectation): void {
    expect(packageConfigProblems([$key => $value]))->toBe(["http-basics.{$key} must be {$expectation}."]);
})->with(function (): Generator {
    foreach (['request_id.trust_wildcard_proxies', 'security.csp.nonce', 'security.hsts.include_subdomains', 'security.hsts.preload', 'security.baseline_on_api_routes', 'idempotency.schedule', 'idempotency.require_json', 'idempotency.anonymous.enabled'] as $key) {
        yield $key => [$key, 'yes', 'a boolean'];
    }

    foreach (['locale.cookie', 'locale.fallback', 'security.x_frame_options', 'security.referrer_policy', 'security.permissions_policy'] as $key) {
        yield $key => [$key, ['value'], 'a string'];
    }

    foreach (['locale.max_header_bytes', 'locale.max_languages', 'security.hsts.max_age_seconds', 'idempotency.ttl_seconds', 'idempotency.lock_ttl_seconds', 'idempotency.stale_after_seconds', 'idempotency.max_handler_seconds', 'idempotency.max_key_length', 'idempotency.max_body_bytes', 'idempotency.max_response_bytes'] as $key) {
        yield $key => [$key, 'many', 'an integer'];
    }

    foreach (['security.csp.policy', 'security.csp.report_only_policy', 'security.csp.report_uri', 'idempotency.cache_store', 'idempotency.database.connection', 'idempotency.replay_header'] as $key) {
        yield $key => [$key, 5, 'a string or null'];
    }
});

it('refuses control characters in every configured header value', function (string $key): void {
    expect(packageConfigProblems([$key => "a\nb"]))->toContain("http-basics.{$key} must not contain control characters.");
})->with(['security.x_frame_options', 'security.referrer_policy', 'security.permissions_policy', 'security.csp.policy', 'security.csp.report_only_policy']);

it('accepts values at the edge of what each check allows', function (array $overrides): void {
    expect(packageConfigProblems($overrides))->toBe([]);
})->with([
    'one language' => [['locale.max_languages' => 1]],
    'problem details' => [['errors.format' => 'problem_details']],
    'no documentation link' => [['idempotency.documentation_url' => '']],
    'lowest port' => [['idempotency.documentation_url' => 'https://docs.test:1/errors']],
    'highest port' => [['idempotency.documentation_url' => 'https://docs.test:65535/errors']],
    'space before the pattern' => [['request_id.accept_pattern' => ' /\A[a-z]{8}\z/']],
]);

it('still finds a report-only policy behind a policy of the wrong type under the strict profile', function (): void {
    expect(packageConfigProblems(['security.csp.profile' => 'strict', 'security.csp.policy' => 5, 'security.csp.report_only_policy' => "default-src 'self'"]))
        ->toHaveCount(2)
        ->{1}->toStartWith('http-basics.security.csp.report_only_policy cannot be set');
});
