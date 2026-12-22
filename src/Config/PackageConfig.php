<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Config;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;
use Qiick\HttpBasics\RequestId\RequestIdAcceptFromEnum;
use Qiick\HttpBasics\Security\CspModeEnum;
use Qiick\HttpBasics\Uploads\ConfigUploadPolicyResolver;

/**
 * @internal Typed reads of `http-basics.*`. A key that is missing (a block a
 * product published before the key existed: `mergeConfigFrom()` merges only the
 * top level), or a present null or blank string, takes the default in defaults().
 * A present value of the wrong type is refused: a fallback would hide a typo,
 * and `(int) '12.9'` or `(bool) 'false'` would change a security setting.
 *
 * The defaults are constants, not config/http-basics.php evaluated again: that file
 * reads the same environment, so a blank or `null` env var would come back as its
 * own fallback, and under `config:cache` the environment is not loaded at all.
 * PackageConfigTest keeps defaults() equal to the file read with no env vars set.
 */
final class PackageConfig
{
    /** Method length supported by the idempotency reference schema. */
    private const int MAX_IDEMPOTENCY_METHOD_LENGTH = 16;

    /**
     * The shipped default of every key that has one, by its path under `http-basics.`.
     *
     * @return array<string, string|int|bool|array<mixed>>
     */
    public static function defaults(): array
    {
        return [
            'errors.format' => 'fleet',
            'uploads.magic_signatures' => [
                'pdf' => ['255044462D'],
                'jpg' => ['FFD8FF'],
                'jpeg' => ['FFD8FF'],
                'png' => ['89504E470D0A1A0A'],
                'gif' => ['474946383761', '474946383961'],
                /*
                 * RIFF: a prefix check only. The `WEBP` tag at offset 8 is left to the MIME
                 * sniff, which must still say image/webp.
                 */
                'webp' => ['52494646'],
            ],
            'uploads.contexts' => [
                'files' => [
                    'allowed_extensions' => ['pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'txt'],
                    'allowed_mime_types' => [
                        'application/pdf',
                        'image/png',
                        'image/jpeg',
                        'image/gif',
                        'image/webp',
                        'text/plain',
                    ],
                    'max_bytes' => 10 * 1024 * 1024,
                    'allows_svg' => false,
                    /*
                     * Archives (zip, docx, 7z, tar.gz, …) are refused unless true. A
                     * context that accepts them must validate every extracted file.
                     */
                    'allows_archives' => false,
                    'content_type_mismatch' => 'reject',
                    'max_uncompressed_ratio' => 100,
                    /*
                     * Absolute ceiling on the real inflated bytes of an archive, measured
                     * in streaming whatever its headers declare.
                     */
                    'max_uncompressed_bytes' => 256 * 1024 * 1024,
                ],
            ],
            'request_id.hidden_context_keys' => ['http_basics.request_id'],
            'request_id.accept_pattern' => '/\A(?=[A-Za-z0-9\-_.:]{8,128}$)(?=.*[A-Za-z0-9])[A-Za-z0-9\-_.:]+\z/D',
            'request_id.accept_from' => 'trusted_proxy',
            'request_id.trust_wildcard_proxies' => false,
            'request_id.outbound.allowed_hosts' => [],
            'locale.supported' => [],
            'api_routes' => ['api', 'api/*', 'mcp', 'mcp/*'],
            'locale.cookie' => 'locale',
            'locale.fallback' => 'en',
            'locale.max_header_bytes' => 1024,
            'locale.max_languages' => 20,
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

    /** Builds upload policies at boot as well as when resolving the default binding. */
    public function uploadPolicyResolver(): ConfigUploadPolicyResolver
    {
        $contexts = $this->value('uploads.contexts');
        $magic = $this->value('uploads.magic_signatures');

        if (! is_array($contexts)) {
            throw new InvalidArgumentException('http-basics.uploads.contexts must map context names to policy arrays.');
        }

        if (! is_array($magic)) {
            throw new InvalidArgumentException('http-basics.uploads.magic_signatures must map extensions to lists of signatures.');
        }

        return new ConfigUploadPolicyResolver($contexts, $magic);
    }

    /**
     * @return non-empty-list<string>
     *
     * @throws InvalidArgumentException for methods the middleware cannot apply or persist.
     */
    public function idempotencyMethods(): array
    {
        $methods = $this->value('idempotency.methods');
        $message = 'http-basics.idempotency.methods must be a non-empty list of HTTP method tokens of at most '.self::MAX_IDEMPOTENCY_METHOD_LENGTH.' characters.';

        if (! is_array($methods) || ! array_is_list($methods) || $methods === []) {
            throw new InvalidArgumentException($message);
        }

        $normalized = [];

        foreach ($methods as $method) {
            if (! is_string($method) || strlen($method) > self::MAX_IDEMPOTENCY_METHOD_LENGTH
                || preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/D', $method) !== 1) {
                throw new InvalidArgumentException($message);
            }

            $normalized[] = strtoupper($method);
        }

        return $normalized;
    }

    /** Resolve the configured subject model without consulting the request's active guard. */
    public function idempotencySubjectModel(): ?string
    {
        $model = $this->value('idempotency.database.subject_model') ?? $this->config->get('auth.providers.users.model');

        return is_string($model) && is_a($model, Authenticatable::class, true) ? $model : null;
    }

    /** @throws InvalidArgumentException for an unknown request ID trust policy. */
    public function requestIdAcceptFrom(): RequestIdAcceptFromEnum
    {
        $acceptFrom = $this->value('request_id.accept_from');

        return (is_string($acceptFrom) ? RequestIdAcceptFromEnum::tryFrom($acceptFrom) : null)
            ?? throw new InvalidArgumentException('http-basics.request_id.accept_from must be trusted_proxy, any, or never.');
    }

    /** @throws InvalidArgumentException for an unknown CSP mode. */
    public function cspMode(): CspModeEnum
    {
        $cspMode = $this->value('security.csp.mode');

        return (is_string($cspMode) ? CspModeEnum::tryFrom($cspMode) : null)
            ?? throw new InvalidArgumentException('http-basics.security.csp.mode must be enforce, report-only, or both.');
    }

    /**
     * `vite` (the default) or `strict` (ASVS Level 2: nonce always on, `base-uri 'none'`).
     *
     * @return 'vite'|'strict'
     *
     * @throws InvalidArgumentException for an unknown CSP profile.
     */
    public function cspProfile(): string
    {
        return match ($this->value('security.csp.profile')) {
            'vite' => 'vite',
            'strict' => 'strict',
            default => throw new InvalidArgumentException('http-basics.security.csp.profile must be vite or strict.'),
        };
    }

    /** The strict profile needs the nonce, so it turns it on whatever `nonce` says. */
    public function shouldUseCspNonce(): bool
    {
        return $this->bool('security.csp.nonce') || $this->cspProfile() === 'strict';
    }

    /**
     * A non-empty string, or the default when the key is missing, null or blank.
     *
     * @throws InvalidArgumentException when the value is present and is not a string
     */
    public function string(string $key): string
    {
        $value = $this->value($key);

        if ($value === null || $value === '') {
            return $this->defaultString($key);
        }

        if (! is_string($value)) {
            $default = self::defaults()[$key] ?? null;

            if (! is_string($default)) {
                throw new \LogicException("No string default for http-basics.{$key}.");
            }

            throw new InvalidArgumentException("http-basics.{$key} must be a string.");
        }

        return $value;
    }

    /**
     * A trimmed non-empty string, or null: for keys that are off when set blank or
     * null. Only a missing key takes the default, if there is one. A present value
     * of another type is refused: treating it as off would hide a typo.
     *
     * @throws InvalidArgumentException when the value is present and is not a string or null
     */
    public function optionalString(string $key): ?string
    {
        $value = $this->value($key);

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("http-basics.{$key} must be a string or null.");
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * An integer, a decimal integer string, or the default when the key is missing or null.
     *
     * A numeric string such as `12.9` or `1e2` is refused: casting it would truncate.
     *
     * @throws InvalidArgumentException when the value is present and is not an integer
     */
    public function int(string $key): int
    {
        $value = $this->value($key);

        if ($value === null) {
            $default = self::defaults()[$key] ?? null;

            return is_int($default) ? $default : throw new \LogicException("No integer default for http-basics.{$key}.");
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            // Earlier published configs cast values such as '0060' to decimal integers.
            // Strip leading zeros before validation, keeping the platform integer range check.
            $decimal = preg_replace('/\A([+-]?)0+(?=[0-9])/', '$1', trim($value));
            $parsed = filter_var($decimal, FILTER_VALIDATE_INT);

            if ($parsed !== false) {
                return $parsed;
            }
        }

        $default = self::defaults()[$key] ?? null;

        if (! is_int($default)) {
            throw new \LogicException("No integer default for http-basics.{$key}.");
        }

        throw new InvalidArgumentException("http-basics.{$key} must be an integer.");
    }

    /**
     * The value as a boolean; null takes the default, so a `false` stays false.
     *
     * @throws InvalidArgumentException when the value is present and is not a bool
     */
    public function bool(string $key): bool
    {
        $value = $this->value($key) ?? self::defaults()[$key] ?? false;

        if (! is_bool($value)) {
            throw new InvalidArgumentException("http-basics.{$key} must be a boolean.");
        }

        return $value;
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
     */
    public function value(string $key): mixed
    {
        $path = 'http-basics.'.$key;

        return $this->config->has($path) ? $this->config->get($path) : self::defaults()[$key] ?? null;
    }

    private function defaultString(string $key): string
    {
        $default = self::defaults()[$key] ?? null;

        return is_string($default) ? $default : throw new \LogicException("No string default for http-basics.{$key}.");
    }
}
