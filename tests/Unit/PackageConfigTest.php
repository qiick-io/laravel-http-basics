<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Qiick\HttpBasics\Config\PackageConfig;

/**
 * @param  array<mixed>  $configured  http-basics.* as a product set it
 */
function packageConfig(array $configured): PackageConfig
{
    return new PackageConfig(new Repository(['http-basics' => $configured]));
}

it('reads a non-empty string, else the default', function (mixed $configured, string $expected): void {
    expect(packageConfig(['locale' => ['cookie' => $configured]])->string('locale.cookie'))->toBe($expected);
})->with([
    'set' => ['lang', 'lang'],
    'empty' => ['', 'locale'],
    'null' => [null, 'locale'],
]);

it('refuses a string key that is present and not a string', function (): void {
    expect(fn () => packageConfig(['locale' => ['cookie' => ['lang']]])->string('locale.cookie'))
        ->toThrow(InvalidArgumentException::class, 'http-basics.locale.cookie must be a string.');
});

it('reads the default string of a missing key', function (): void {
    expect(packageConfig(['locale' => []])->string('locale.cookie'))->toBe('locale');
});

it('refuses a string key with no string default', function (): void {
    expect(fn () => packageConfig([])->string('locale.max_languages'))
        ->toThrow(LogicException::class, 'No string default for http-basics.locale.max_languages.');
});

it('reads an optional string trimmed, or null when blank or null', function (mixed $configured, ?string $expected): void {
    expect(packageConfig(['idempotency' => ['replay_header' => $configured]])->optionalString('idempotency.replay_header'))->toBe($expected);
})->with([
    'set' => ['  X-Replayed  ', 'X-Replayed'],
    'blank' => ['   ', null],
    'null' => [null, null],
]);

it('refuses an optional string that is present and not a string', function (): void {
    expect(fn () => packageConfig(['idempotency' => ['replay_header' => 5]])->optionalString('idempotency.replay_header'))
        ->toThrow(InvalidArgumentException::class, 'http-basics.idempotency.replay_header must be a string or null.');
});

it('reads the default of a missing optional string, or null without one', function (): void {
    expect(packageConfig([])->optionalString('idempotency.replay_header'))->toBe('Idempotent-Replayed')
        ->and(packageConfig([])->optionalString('idempotency.documentation_url'))->toBeNull();
});

it('reads an integer or a decimal integer string, else the default when null', function (mixed $configured, int $expected): void {
    expect(packageConfig(['locale' => ['max_languages' => $configured]])->int('locale.max_languages'))->toBe($expected);
})->with([
    'int' => [30, 30],
    'numeric string' => ['45', 45],
    'padded decimal string' => ['0045', 45],
    'signed padded decimal string' => [' -0045 ', -45],
    'padded zero' => ['000', 0],
    'zero' => [0, 0],
    'null' => [null, 20],
]);

it('refuses an integer key that is not an integer', function (mixed $configured): void {
    expect(fn () => packageConfig(['locale' => ['max_languages' => $configured]])->int('locale.max_languages'))
        ->toThrow(InvalidArgumentException::class, 'http-basics.locale.max_languages must be an integer.');
})->with([
    'float' => [12.9],
    'decimal string' => ['12.9'],
    'scientific string' => ['1e2'],
    'padded scientific string' => ['001e2'],
    'out of range' => ['00'.PHP_INT_MAX.'0'],
    'not numeric' => ['abc'],
]);

it('refuses an integer key with no integer default', function (): void {
    expect(fn () => packageConfig([])->int('locale.cookie'))
        ->toThrow(LogicException::class, 'No integer default for http-basics.locale.cookie.');
});

it('reads a boolean, taking the default only when null or missing', function (mixed $configured, bool $expected): void {
    expect(packageConfig(['security' => ['baseline_on_api_routes' => $configured]])->bool('security.baseline_on_api_routes'))->toBe($expected);
})->with([
    'false over the default true' => [false, false],
    'true' => [true, true],
    'null takes the default true' => [null, true],
]);

it('refuses a boolean key that is not a real bool', function (mixed $configured): void {
    expect(fn () => packageConfig(['request_id' => ['trust_wildcard_proxies' => $configured]])->bool('request_id.trust_wildcard_proxies'))
        ->toThrow(InvalidArgumentException::class, 'http-basics.request_id.trust_wildcard_proxies must be a boolean.');
})->with([
    'string false' => ['false'],
    'zero' => [0],
    'one' => [1],
]);

it('reads false for a boolean with no default', function (): void {
    expect(packageConfig([])->bool('security.unknown'))->toBeFalse()
        ->and(packageConfig([])->bool('idempotency.anonymous.enabled'))->toBeFalse()
        ->and(packageConfig([])->bool('security.baseline_on_api_routes'))->toBeTrue();
});

it('reads the non-empty strings of a list, or of the default when not a list', function (mixed $configured, array $expected): void {
    expect(packageConfig(['idempotency' => ['methods' => $configured]])->stringList('idempotency.methods'))->toBe($expected);
})->with([
    'a list' => [['PUT', '', null, 'DELETE'], ['PUT', 'DELETE']],
    'an empty list' => [[], []],
    'not a list' => ['PUT', ['POST', 'PATCH']],
    'null' => [null, ['POST', 'PATCH']],
]);

it('reads an empty list for a list key with no default', function (): void {
    expect(packageConfig(['other' => 'x'])->stringList('other'))->toBe([]);
});

it('reads a present value as it is, even null, and a missing one as its default', function (): void {
    expect(packageConfig(['errors' => ['format' => null]])->value('errors.format'))->toBeNull()
        ->and(packageConfig(['errors' => ['format' => 'nope']])->value('errors.format'))->toBe('nope')
        ->and(packageConfig(['errors' => []])->value('errors.format'))->toBe('fleet')
        ->and(packageConfig([])->value('errors.problem_type_base_uri'))->toBeNull();
});

it('ignores a previous config key', function (): void {
    $config = packageConfig([
        'locale' => ['machine_doors' => ['api/v2', 'mcp']],
        'security' => [
            'baseline_on_machine_doors' => false,
            'hsts' => ['max_age' => 31536000],
        ],
    ]);

    expect($config->stringList('api_routes'))->toBe(['api', 'api/*', 'mcp', 'mcp/*'])
        ->and($config->bool('security.baseline_on_api_routes'))->toBeTrue()
        ->and($config->int('security.hsts.max_age_seconds'))->toBe(0);
});

it('keeps the defaults equal to the shipped config file read with no env vars', function (): void {
    $environmentVariables = array_filter(
        array_keys(getenv() + $_ENV + $_SERVER),
        static fn (string|int $name): bool => is_string($name) && (str_starts_with($name, 'HTTP_BASICS_') || $name === 'APP_FALLBACK_LOCALE'),
    );

    expect($environmentVariables)->toBe([]);

    /** @var array<string, mixed> $shippedConfig */
    $shippedConfig = require __DIR__.'/../../config/http-basics.php';
    // Lists and whole upload maps are atomic defaults. Null leaves are off by default.
    $shippedDefaults = array_filter(shippedLeaves($shippedConfig), static fn (mixed $value): bool => $value !== null);
    $defaults = PackageConfig::defaults();
    ksort($shippedDefaults);
    ksort($defaults);

    expect($defaults)->toBe($shippedDefaults);
});

/**
 * @param  array<mixed>  $config
 * @return array<string, mixed>
 */
function shippedLeaves(array $config, string $prefix = ''): array
{
    $leaves = [];

    foreach ($config as $key => $value) {
        if (is_array($value) && ! array_is_list($value) && $prefix !== 'uploads.') {
            $leaves += shippedLeaves($value, $prefix.$key.'.');

            continue;
        }

        $leaves[$prefix.$key] = $value;
    }

    return $leaves;
}
