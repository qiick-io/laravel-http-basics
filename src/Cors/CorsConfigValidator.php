<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Cors;

/**
 * @api Boot-time CORS config checks for credentialed wildcards and origin shape.
 *
 * With `supports_credentials`, Fruitcake treats any `*` in an origin string and
 * any `allowed_origins_patterns` entry as a reflector, and echoes every requested
 * header for `allowed_headers: ['*']`; all three are rejected here.
 * Concrete origins are normalised through {@see OriginNormalizer}.
 * Every camelCase alias Fruitcake reads (`allowedOrigins`, `supportsCredentials`, ...)
 * is refused: Fruitcake prefers it over the snake_case key this validator checks.
 */
final class CorsConfigValidator
{
    /**
     * Fruitcake's camelCase option names, mapped to the snake_case key Laravel publishes.
     *
     * @internal Mirrors the third-party library and grows with it; not part of the public API.
     *
     * @return array<string, string>
     */
    public static function camelCaseAliases(): array
    {
        return [
            'allowedOrigins' => 'allowed_origins',
            'allowedOriginsPatterns' => 'allowed_origins_patterns',
            'allowedMethods' => 'allowed_methods',
            'allowedHeaders' => 'allowed_headers',
            'exposedHeaders' => 'exposed_headers',
            'supportsCredentials' => 'supports_credentials',
            'maxAge' => 'max_age',
        ];
    }

    public function __construct(
        private OriginNormalizer $originNormalizer = new OriginNormalizer,
    ) {}

    /**
     * @param  array<mixed, mixed>  $cors
     * @return array<mixed, mixed> CORS config with normalised concrete origins
     */
    public function validate(array $cors): array
    {
        // Fruitcake reads each camelCase alias before its snake_case key, so an
        // unvalidated alias would decide origins, headers or credentials on its own.
        foreach (self::camelCaseAliases() as $alias => $key) {
            if (array_key_exists($alias, $cors)) {
                throw new \InvalidArgumentException(sprintf('cors.%s is not accepted; use cors.%s.', $alias, $key));
            }
        }

        // Null is treated as off, matching Laravel's published cors.php default.
        $configuredCredentials = $cors['supports_credentials'] ?? false;

        if (! is_bool($configuredCredentials)) {
            throw new \InvalidArgumentException('cors.supports_credentials must be a boolean.');
        }

        $shouldSupportCredentials = $configuredCredentials === true;

        $origins = $cors['allowed_origins'] ?? [];
        $normalizedOrigins = [];

        if (is_array($origins)) {
            foreach ($origins as $origin) {
                if (! is_string($origin)) {
                    throw new \InvalidArgumentException(
                        'cors.allowed_origins entries must be strings.',
                    );
                }

                if (str_contains($origin, '*')) {
                    if ($shouldSupportCredentials) {
                        throw new \InvalidArgumentException(
                            'cors.allowed_origins must not contain wildcards when supports_credentials is true.',
                        );
                    }

                    $normalizedOrigins[] = $origin;

                    continue;
                }

                $normalized = $this->originNormalizer->normalize($origin);

                if ($normalized === null) {
                    throw new \InvalidArgumentException(
                        'cors.allowed_origins contains an invalid origin: '.$origin,
                    );
                }

                $normalizedOrigins[] = $normalized;
            }
        }

        $cors['allowed_origins'] = $normalizedOrigins;

        $patterns = $cors['allowed_origins_patterns'] ?? [];

        if ($shouldSupportCredentials && is_array($patterns) && $patterns !== []) {
            throw new \InvalidArgumentException(
                'cors.allowed_origins_patterns must be empty when supports_credentials is true (patterns are not host-anchored allowlists).',
            );
        }

        $allowedHeaders = $cors['allowed_headers'] ?? [];

        // Fruitcake answers `*` by echoing every requested header, `Authorization` included.
        if ($shouldSupportCredentials && is_array($allowedHeaders) && in_array('*', $allowedHeaders, true)) {
            throw new \InvalidArgumentException(
                'cors.allowed_headers must not contain * when supports_credentials is true.',
            );
        }

        $exposed = $cors['exposed_headers'] ?? [];

        if ($shouldSupportCredentials && is_array($exposed) && in_array('*', $exposed, true)) {
            throw new \InvalidArgumentException(
                'cors.exposed_headers must not contain * when supports_credentials is true.',
            );
        }

        return $cors;
    }
}
