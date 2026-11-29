<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Config;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Qiick\HttpBasics\RequestId\RequestIdAcceptFromEnum;
use Qiick\HttpBasics\Security\CspModeEnum;

/**
 * @internal Typed reads of `http-basics.*` with one fallback rule: a key that is
 * missing (a block a product published before the key existed: `mergeConfigFrom()`
 * merges only the top level), or a value of the wrong type or blank, falls back
 * to the default in defaults().
 *
 * The defaults are constants, not config/http-basics.php evaluated again: that file
 * reads the same environment, so a blank or `null` env var would come back as its
 * own fallback, and under `config:cache` the environment is not loaded at all.
 * PackageConfigTest keeps defaults() equal to the file read with no env vars set.
 */
final class PackageConfig
{
    /**
     * Previous names of keys a beta product may already have published. A current
     * key wins when it holds a non-default value; a previous name still wins when
     * the current one carries only the shipped default, which is what a product
     * overriding the old key at runtime sees after the shipped file is merged.
     *
     * @var array<string, string>
     */
    private const array RENAMED_KEYS = [
        'locale.api_routes' => 'locale.machine_doors',
        'security.baseline_on_api_routes' => 'security.baseline_on_machine_doors',
        'security.hsts.max_age_seconds' => 'security.hsts.max_age',
    ];

    /**
     * The shipped default of every key that has one, by its path under `http-basics.`.
     *
     * @return array<string, string|int|bool|list<string>>
     */
    public static function defaults(): array
    {
        return [
            'errors.format' => 'fleet',
            'request_id.hidden_context_keys' => ['http_basics.request_id'],
            'request_id.accept_pattern' => '/\A(?=[A-Za-z0-9\-_.:]{8,128}$)(?=.*[A-Za-z0-9])[A-Za-z0-9\-_.:]+\z/D',
            'request_id.accept_from' => 'trusted_proxy',
            'request_id.trust_wildcard_proxies' => false,
            'request_id.outbound.allowed_hosts' => [],
            'locale.supported' => [],
            'locale.api_routes' => ['api', 'api/*', 'mcp', 'mcp/*'],
            'locale.cookie' => 'locale',
            'locale.fallback' => 'en',
            'locale.max_header_bytes' => 1024,
            'locale.max_languages' => 20,
            'security.enabled' => true,
            'security.x_frame_options' => 'DENY',
            'security.referrer_policy' => 'strict-origin-when-cross-origin',
            'security.permissions_policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
            'security.csp.mode' => 'enforce',
            'security.csp.profile' => 'vite',
            'security.csp.nonce' => false,
            'security.csp.script_hashes' => [],
            'security.hsts.max_age_seconds' => 0,
            'security.hsts.include_subdomains' => false,
            'security.hsts.preload' => false,
            'security.baseline_on_api_routes' => true,
            'idempotency.store' => 'cache',
            'idempotency.schedule' => true,
            'idempotency.database.table' => 'idempotency_records',
            'idempotency.ttl_seconds' => 86400,
            'idempotency.lock_ttl_seconds' => 60,
            'idempotency.max_handler_seconds' => 55,
            'idempotency.stale_after_seconds' => 60,
            'idempotency.key_format' => 'uuid',
            'idempotency.max_key_length' => 128,
            'idempotency.max_body_bytes' => 1048576,
            'idempotency.max_response_bytes' => 1048576,
            'idempotency.replay_header' => 'Idempotent-Replayed',
            'idempotency.methods' => ['POST', 'PATCH'],
            'idempotency.require_json' => true,
            'idempotency.anonymous.enabled' => false,
            'idempotency.anonymous.components' => ['ip', 'user_agent', 'route'],
            'idempotency.replay_headers' => [
                'Content-Type',
                'Content-Language',
                'Cache-Control',
                'Vary',
                'Retry-After',
                'Deprecation',
                'Sunset',
                'Link',
                'WWW-Authenticate',
                'Location',
            ],
            'idempotency.denied_replay_headers' => [
                'Authorization',
                'Proxy-Authenticate',
                'Set-Cookie',
                'X-Api-Key',
                'X-Api-Secret',
                'X-Webhook-Signature',
            ],
        ];
    }

    public function __construct(
        private ConfigRepository $config,
    ) {}

    /** @throws \InvalidArgumentException for an unknown request ID trust policy. */
    public function requestIdAcceptFrom(): RequestIdAcceptFromEnum
    {
        $acceptFrom = $this->value('request_id.accept_from');

        return (is_string($acceptFrom) ? RequestIdAcceptFromEnum::tryFrom($acceptFrom) : null)
            ?? throw new \InvalidArgumentException('http-basics.request_id.accept_from must be trusted_proxy, any, or never.');
    }

    /** @throws \InvalidArgumentException for an unknown CSP mode. */
    public function cspMode(): CspModeEnum
    {
        $cspMode = $this->value('security.csp.mode');

        return (is_string($cspMode) ? CspModeEnum::tryFrom($cspMode) : null)
            ?? throw new \InvalidArgumentException('http-basics.security.csp.mode must be enforce, report-only, off, or both.');
    }

    /**
     * `vite` (the default) or `strict` (ASVS Level 2: nonce always on, `base-uri 'none'`).
     *
     * @return 'vite'|'strict'
     *
     * @throws \InvalidArgumentException for an unknown CSP profile.
     */
    public function cspProfile(): string
    {
        return match ($this->value('security.csp.profile')) {
            'vite' => 'vite',
            'strict' => 'strict',
            default => throw new \InvalidArgumentException('http-basics.security.csp.profile must be vite or strict.'),
        };
    }

    /** The strict profile needs the nonce, so it turns it on whatever `nonce` says. */
    public function shouldUseCspNonce(): bool
    {
        return $this->bool('security.csp.nonce') || $this->cspProfile() === 'strict';
    }

    /**
     * A non-empty string, or the default.
     */
    public function string(string $key): string
    {
        $value = $this->value($key);

        return is_string($value) && $value !== '' ? $value : $this->defaultString($key);
    }

    /**
     * A trimmed non-empty string, or null: for keys that are off when set blank or
     * null. Only a missing key takes the default, if there is one.
     */
    public function optionalString(string $key): ?string
    {
        $value = $this->value($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * An integer, or a numeric string read as one, or the default.
     */
    public function int(string $key): int
    {
        $value = $this->value($key);

        if (is_int($value) || (is_string($value) && is_numeric($value))) {
            return (int) $value;
        }

        $default = self::defaults()[$key] ?? null;

        return is_int($default) ? $default : throw new \LogicException("No integer default for http-basics.{$key}.");
    }

    /**
     * The value as a boolean; null takes the default, so a `false` stays false.
     */
    public function bool(string $key): bool
    {
        return (bool) ($this->value($key) ?? self::defaults()[$key] ?? false);
    }

    /**
     * The non-empty strings of a list, or of the default when the value is not a list.
     *
     * @return list<string>
     */
    public function stringList(string $key): array
    {
        $value = $this->value($key);
        $configuredValues = is_array($value) ? $value : self::defaults()[$key] ?? [];

        return array_values(array_filter(
            is_array($configuredValues) ? $configuredValues : [],
            static fn (mixed $item): bool => is_string($item) && $item !== '',
        ));
    }

    /**
     * The value as configured, or the default when the key is missing, for keys with
     * their own validation: a value that is present stays as it is, even null.
     *
     * The shipped file always writes the current name with its default, so a product
     * that overrides a previous name at runtime would otherwise be masked by that
     * untouched default. A current value equal to the shipped default therefore does
     * not outrank a present previous name; any other current value still wins.
     */
    public function value(string $key): mixed
    {
        $path = 'http-basics.'.$key;
        $previousName = self::RENAMED_KEYS[$key] ?? null;

        if ($previousName !== null && $this->config->has('http-basics.'.$previousName)) {
            $previousValue = $this->config->get('http-basics.'.$previousName);

            if (! $this->config->has($path) || $this->config->get($path) === (self::defaults()[$key] ?? null)) {
                return $previousValue;
            }
        }

        return $this->config->has($path) ? $this->config->get($path) : self::defaults()[$key] ?? null;
    }

    private function defaultString(string $key): string
    {
        $default = self::defaults()[$key] ?? null;

        return is_string($default) ? $default : throw new \LogicException("No string default for http-basics.{$key}.");
    }
}
