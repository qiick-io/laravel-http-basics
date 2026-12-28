<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Config;

use Generator;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;
use Qiick\HttpBasics\Cors\CorsConfigValidator;
use Qiick\HttpBasics\Idempotency\IdempotencyKeyFormatEnum;
use Qiick\HttpBasics\Security\ViteFriendlyCspPolicyBuilder;

/**
 * @internal Shares the boot-time checks with the deploy command so diagnostics
 * cannot drift from the configuration the service provider accepts.
 */
final class PackageConfigValidator
{
    public function __construct(
        private readonly ConfigRepository $config,
        private readonly PackageConfig $settings,
    ) {}

    /**
     * Boot fails at the first problem. The deploy command can report all of them.
     * A fully valid boot also writes the normalized origins back to Laravel config.
     *
     * @return Generator<int, InvalidArgumentException>
     */
    public function problems(bool $shouldNormalizeCors = false): Generator
    {
        $migrationsLoad = $this->settings->value('migrations.load');

        if ($migrationsLoad !== null && ! is_bool($migrationsLoad)) {
            yield new InvalidArgumentException('http-basics.migrations.load must be a boolean or null.');
        }

        yield from $this->booleanProblems();
        yield from $this->typedScalarProblems();
        yield from $this->localeProblems();
        yield from $this->headerValueProblems();
        yield from $this->documentationUriProblems();
        yield from $this->idempotencyProblems();

        if (! in_array($this->settings->value('errors.format'), ['fleet', 'problem_details'], true)) {
            yield new InvalidArgumentException('http-basics.errors.format must be fleet or problem_details.');
        }

        foreach ([
            $this->settings->idempotencyMethods(...),
            $this->settings->uploadPolicyResolver(...),
            $this->settings->requestIdAcceptFrom(...),
            $this->validateRequestIdAcceptPattern(...),
            $this->validateOutboundHosts(...),
            $this->validateApiRoutes(...),
            $this->settings->cspMode(...),
            $this->validateStrictCspProfile(...),
            $this->validateCspHashes(...),
        ] as $validate) {
            try {
                $validate();
            } catch (InvalidArgumentException $exception) {
                yield $exception;
            }
        }

        $cors = $this->config->get('cors');

        if (is_array($cors)) {
            try {
                $normalizedCors = (new CorsConfigValidator)->validate($cors);
            } catch (InvalidArgumentException $exception) {
                yield $exception;

                return;
            }

            if ($shouldNormalizeCors) {
                $this->config->set('cors', $normalizedCors);
            }
        }
    }

    /** @return Generator<int, InvalidArgumentException> */
    private function idempotencyProblems(): Generator
    {
        $settings = $this->settings;

        foreach ([
            'ttl_seconds', 'lock_ttl_seconds', 'stale_after_seconds', 'max_handler_seconds',
            'max_key_length', 'max_body_bytes', 'max_response_bytes',
        ] as $positiveKey) {
            $configured = $this->configuredInteger('idempotency.'.$positiveKey);

            if ($configured !== null && $configured <= 0) {
                yield new InvalidArgumentException("http-basics.idempotency.{$positiveKey} must be greater than 0.");
            }
        }

        $ttlSeconds = $this->configuredInteger('idempotency.ttl_seconds');
        $lockTtlSeconds = $this->configuredInteger('idempotency.lock_ttl_seconds');
        $maxHandlerSeconds = $this->configuredInteger('idempotency.max_handler_seconds');
        $staleAfterSeconds = $this->configuredInteger('idempotency.stale_after_seconds');

        if ($ttlSeconds !== null && $lockTtlSeconds !== null && max($ttlSeconds, $lockTtlSeconds) > 86400) {
            yield new InvalidArgumentException('Idempotency records and locks must expire within 24 hours.');
        }

        // An expired record can be pruned, so it must outlive its claim lock.
        if ($ttlSeconds !== null && $lockTtlSeconds !== null && $ttlSeconds <= $lockTtlSeconds) {
            yield new InvalidArgumentException(
                'http-basics.idempotency.ttl_seconds must be greater than http-basics.idempotency.lock_ttl_seconds.',
            );
        }

        // Equal budgets leave no margin: the lock can expire while the handler is still allowed to run.
        if ($lockTtlSeconds !== null && $maxHandlerSeconds !== null && $lockTtlSeconds <= $maxHandlerSeconds) {
            yield new InvalidArgumentException(
                'http-basics.idempotency.lock_ttl_seconds must be greater than max_handler_seconds.',
            );
        }

        if ($staleAfterSeconds !== null && $maxHandlerSeconds !== null && $staleAfterSeconds < $maxHandlerSeconds) {
            yield new InvalidArgumentException(
                'http-basics.idempotency.stale_after_seconds must be at least max_handler_seconds.',
            );
        }

        if ($settings->value('idempotency.database.subject_model') !== null && $settings->idempotencySubjectModel() === null) {
            yield new InvalidArgumentException('http-basics.idempotency.database.subject_model must be an Authenticatable class or null.');
        }

        $keyFormat = $settings->value('idempotency.key_format');

        if (! is_string($keyFormat) || IdempotencyKeyFormatEnum::tryFrom($keyFormat) === null) {
            yield new InvalidArgumentException('http-basics.idempotency.key_format must be uuid or sf-string.');
        }

        if (! in_array($settings->value('idempotency.store'), ['cache', 'database'], true)) {
            yield new InvalidArgumentException('http-basics.idempotency.store must be cache or database.');
        }

        // Null takes the default (off). Invalid booleans are already reported separately.
        if ($settings->value('idempotency.anonymous.enabled') !== true) {
            return;
        }

        $secret = $settings->value('idempotency.anonymous.secret');

        if (! is_string($secret) || strlen($secret) < 32) {
            yield new InvalidArgumentException(
                'http-basics.idempotency.anonymous.secret must be at least 32 bytes when anonymous idempotency is enabled.',
            );
        }

        // A string such as 'ip' is a mistake to report, not a reason to use the default list.
        $components = $settings->value('idempotency.anonymous.components');

        try {
            $normalized = self::normalizeAnonymousComponents(is_array($components) ? $settings->stringList('idempotency.anonymous.components') : []);

            // Without the IP, unrelated clients can share the same anonymous bucket.
            if (! in_array('ip', $normalized, true)) {
                yield new InvalidArgumentException('http-basics.idempotency.anonymous.components must include ip when anonymous idempotency is enabled.');
            }
        } catch (InvalidArgumentException $exception) {
            yield $exception;
        }
    }

    /** @return Generator<int, InvalidArgumentException> */
    private function booleanProblems(): Generator
    {
        foreach ([
            'request_id.trust_wildcard_proxies',
            'security.csp.nonce',
            'security.hsts.include_subdomains',
            'security.hsts.preload',
            'security.baseline_on_api_routes',
            'idempotency.schedule',
            'idempotency.require_json',
            'idempotency.anonymous.enabled',
        ] as $booleanKey) {
            $configured = $this->settings->value($booleanKey);

            if ($configured !== null && ! is_bool($configured)) {
                yield new InvalidArgumentException("http-basics.{$booleanKey} must be a boolean.");
            }
        }
    }

    /** @return Generator<int, InvalidArgumentException> */
    private function typedScalarProblems(): Generator
    {
        foreach ([
            'locale.cookie',
            'locale.fallback',
            'security.x_frame_options',
            'security.referrer_policy',
            'security.permissions_policy',
        ] as $stringKey) {
            try {
                $this->settings->string($stringKey);
            } catch (InvalidArgumentException $exception) {
                yield $exception;
            }
        }

        foreach ([
            'locale.max_header_bytes',
            'locale.max_languages',
            'security.hsts.max_age_seconds',
            'idempotency.ttl_seconds',
            'idempotency.lock_ttl_seconds',
            'idempotency.stale_after_seconds',
            'idempotency.max_handler_seconds',
            'idempotency.max_key_length',
            'idempotency.max_body_bytes',
            'idempotency.max_response_bytes',
        ] as $integerKey) {
            try {
                $this->settings->int($integerKey);
            } catch (InvalidArgumentException $exception) {
                yield $exception;
            }
        }

        foreach ([
            'security.csp.policy',
            'security.csp.report_only_policy',
            'security.csp.report_uri',
            'idempotency.cache_store',
            'idempotency.database.connection',
            'idempotency.replay_header',
        ] as $optionalStringKey) {
            try {
                $this->settings->optionalString($optionalStringKey);
            } catch (InvalidArgumentException $exception) {
                yield $exception;
            }
        }
    }

    /** @return Generator<int, InvalidArgumentException> */
    private function localeProblems(): Generator
    {
        foreach (['max_header_bytes', 'max_languages'] as $positiveKey) {
            $configured = $this->configuredInteger('locale.'.$positiveKey);

            if ($configured !== null && $configured <= 0) {
                yield new InvalidArgumentException("http-basics.locale.{$positiveKey} must be greater than 0.");
            }
        }
    }

    /**
     * Problem type bases and documentation links are rendered into JSON. A
     * `javascript:` URI would run if a client treated the field as a link.
     *
     * @return Generator<int, InvalidArgumentException>
     */
    private function documentationUriProblems(): Generator
    {
        foreach (['errors.problem_type_base_uri', 'idempotency.documentation_url'] as $uriKey) {
            $configured = $this->settings->value($uriKey);

            if ($configured === null || $configured === '') {
                continue;
            }

            if (! is_string($configured)) {
                yield new InvalidArgumentException(
                    'http-basics.'.$uriKey.' must be an absolute https URI, or an http URI when APP_ENV is local.',
                );

                continue;
            }

            $uri = trim($configured);

            if ($uri !== '' && ! $this->isAllowedDocumentationUri($uri)) {
                yield new InvalidArgumentException(
                    'http-basics.'.$uriKey.' must be an absolute https URI, or an http URI when APP_ENV is local.',
                );
            }
        }
    }

    private function isAllowedDocumentationUri(string $uri): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $uri) === 1) {
            return false;
        }

        // parse_url accepts hosts and paths that are not URI syntax, such as a space.
        // FILTER_VALIDATE_URL still accepts a `%` that is not two hex digits.
        if (filter_var($uri, FILTER_VALIDATE_URL) === false || preg_match('/%(?![0-9A-Fa-f]{2})/', $uri) === 1) {
            return false;
        }

        $parts = parse_url($uri);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        $shouldAllowHttp = $this->config->get('app.env') === 'local';

        return $scheme === 'https' || ($shouldAllowHttp && $scheme === 'http');
    }

    /** Null when the value is present and not an integer; typedScalarProblems already reports that. */
    private function configuredInteger(string $key): ?int
    {
        try {
            return $this->settings->int($key);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** @return Generator<int, InvalidArgumentException> */
    private function headerValueProblems(): Generator
    {
        foreach ([
            'security.x_frame_options',
            'security.referrer_policy',
            'security.permissions_policy',
            'security.csp.policy',
            'security.csp.report_only_policy',
        ] as $headerKey) {
            $configured = $this->settings->value($headerKey);

            if (is_string($configured) && preg_match('/[\x00-\x1F\x7F]/', $configured) === 1) {
                yield new InvalidArgumentException("http-basics.{$headerKey} must not contain control characters.");
            }
        }

        $frameOptions = $this->settings->value('security.x_frame_options');

        // Browsers ignore any other value, which leaves the page open to framing. A blank one takes the default.
        if (is_string($frameOptions) && ! in_array(strtoupper($frameOptions), ['', 'DENY', 'SAMEORIGIN'], true)) {
            yield new InvalidArgumentException('http-basics.security.x_frame_options must be DENY or SAMEORIGIN.');
        }

        try {
            $reportUri = $this->settings->optionalString('security.csp.report_uri');
        } catch (InvalidArgumentException) {
            $reportUri = null;
        }

        // A semicolon starts a new directive; a comma starts a new policy in a CSP list.
        if ($reportUri !== null && preg_match('/[\x00-\x1F\x7F;,]/', $reportUri) === 1) {
            yield new InvalidArgumentException('http-basics.security.csp.report_uri must be a URI without control characters, semicolons, or commas.');
        }

        try {
            $replayHeader = $this->settings->optionalString('idempotency.replay_header');
        } catch (InvalidArgumentException) {
            $replayHeader = null;
        }

        if ($replayHeader !== null && preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/D', $replayHeader) !== 1) {
            yield new InvalidArgumentException('http-basics.idempotency.replay_header must be an HTTP header name.');
        }
    }

    /** @throws InvalidArgumentException when a configured pattern cannot validate the entire request ID. */
    private function validateRequestIdAcceptPattern(): void
    {
        $pattern = $this->settings->value('request_id.accept_pattern');
        $message = 'http-basics.request_id.accept_pattern must be a valid pattern anchored with \A and \z.';

        if (! is_string($pattern) || @preg_match($pattern, '') === false) {
            throw new InvalidArgumentException($message);
        }

        $pattern = ltrim($pattern);
        $closingDelimiter = match ($pattern[0]) {
            '(' => ')',
            '[' => ']',
            '{' => '}',
            '<' => '>',
            default => $pattern[0],
        };
        $closingDelimiterAt = strrpos($pattern, $closingDelimiter);
        $body = substr($pattern, 1, (int) $closingDelimiterAt - 1);

        if (! str_starts_with($body, '\A') || ! str_ends_with($body, '\z')) {
            throw new InvalidArgumentException($message);
        }
    }

    /** @throws InvalidArgumentException for an entry that can never match a host, which would silently stop propagation. */
    private function validateOutboundHosts(): void
    {
        $allowedHosts = $this->settings->value('request_id.outbound.allowed_hosts') ?? [];
        $message = 'http-basics.request_id.outbound.allowed_hosts must be a list of host or host:port entries, or * for every host. A scheme, a path, a trailing dot or a partial wildcard never matches.';

        if (! is_array($allowedHosts)) {
            throw new InvalidArgumentException($message);
        }

        foreach ($allowedHosts as $allowedHost) {
            if (! is_string($allowedHost) || ! $this->canMatchOutboundHost($allowedHost)) {
                throw new InvalidArgumentException($message);
            }
        }
    }

    /** Accepts what RequestIdPropagator can match. It skips a blank entry, as an unset variable gives. */
    private function canMatchOutboundHost(string $allowedHost): bool
    {
        if ($allowedHost === '*') {
            return true;
        }

        $allowedHost = trim($allowedHost);

        if ($allowedHost === '' || filter_var($allowedHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return true;
        }

        if (preg_match('/\A(?:\[([^\]]+)\]|[^\s:\/?#@\[\]*\\\\]+(?<!\.))(?::(\d{1,5}))?\z/', $allowedHost, $matches, PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }

        $ipv6 = $matches[1] ?? null;
        $port = $matches[2] ?? null;

        return ($ipv6 === null || filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false)
            && ($port === null || ((int) $port >= 1 && (int) $port <= 65535));
    }

    /** @throws InvalidArgumentException for a value that would fall back to the default list or match no route. */
    private function validateApiRoutes(): void
    {
        $apiRoutes = $this->settings->value('api_routes');

        // Null takes the default list, as in every other key.
        if ($apiRoutes === null) {
            return;
        }

        $patterns = array_filter($this->settings->stringList('api_routes'), static fn (string $pattern): bool => trim($pattern) !== '');

        if (! is_array($apiRoutes) || $apiRoutes === [] || array_values($patterns) !== array_values($apiRoutes)) {
            throw new InvalidArgumentException('http-basics.api_routes must be a non-empty list of path patterns.');
        }
    }

    /** @throws InvalidArgumentException for an unknown profile, or a global override that would replace the strict policy. */
    private function validateStrictCspProfile(): void
    {
        if ($this->settings->cspProfile() !== 'strict') {
            return;
        }

        foreach (['policy', 'report_only_policy'] as $overrideKey) {
            try {
                $override = $this->settings->optionalString('security.csp.'.$overrideKey);
            } catch (InvalidArgumentException) {
                continue;
            }

            if ($override !== null) {
                throw new InvalidArgumentException("http-basics.security.csp.{$overrideKey} cannot be set with http-basics.security.csp.profile strict: it would replace the strict policy on every route. Relax one route with SecurityHeaderBuilder::KEEP_RESPONSE_CSP_ATTRIBUTE instead.");
            }
        }
    }

    /** @throws InvalidArgumentException when hashes cannot safely be included in the CSP. */
    private function validateCspHashes(): void
    {
        $configuredHashes = $this->settings->value('security.csp.script_hashes');

        // A bare string would otherwise read as no hashes at all, dropping the one it holds.
        if ($configuredHashes !== null && ! is_array($configuredHashes)) {
            throw new InvalidArgumentException('http-basics.security.csp.script_hashes must be a list of hashes.');
        }

        $scriptHashes = $this->settings->stringList('security.csp.script_hashes');
        new ViteFriendlyCspPolicyBuilder(null, $scriptHashes);

        // CSP2+ browsers ignore 'unsafe-inline' once a hash is present. Other inline scripts need the nonce.
        if ($scriptHashes !== [] && ! $this->settings->shouldUseCspNonce()) {
            throw new InvalidArgumentException('http-basics.security.csp.script_hashes needs http-basics.security.csp.nonce: without it a hash turns off \'unsafe-inline\' for every other inline script.');
        }
    }

    /**
     * @param  list<string>  $components
     * @return list<'ip'|'user_agent'|'route'>
     *
     * @throws InvalidArgumentException for an empty list or an unknown component.
     */
    public static function normalizeAnonymousComponents(array $components): array
    {
        $normalized = [];

        foreach ($components as $component) {
            if (! in_array($component, ['ip', 'user_agent', 'route'], true)) {
                throw new InvalidArgumentException(
                    'http-basics.idempotency.anonymous.components may only contain ip, user_agent, and route.',
                );
            }

            $normalized[] = $component;
        }

        if ($normalized === []) {
            throw new InvalidArgumentException(
                'http-basics.idempotency.anonymous.components must contain at least one valid component.',
            );
        }

        return array_values(array_unique($normalized));
    }
}
