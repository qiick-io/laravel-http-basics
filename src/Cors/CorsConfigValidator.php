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
 * `supportsCredentials` is refused: Fruitcake prefers that alias over the
 * snake_case key this validator checks.
 */
final class CorsConfigValidator
{
    public function __construct(
        private OriginNormalizer $originNormalizer = new OriginNormalizer,
    ) {}

    /**
     * @param  array<mixed, mixed>  $cors
     * @return array<mixed, mixed> CORS config with normalised concrete origins
     */
    public function validate(array $cors): array
    {
        // Fruitcake reads supportsCredentials before supports_credentials, so an
        // unvalidated camelCase alias would decide credentials on its own.
        if (array_key_exists('supportsCredentials', $cors)) {
            throw new \InvalidArgumentException('cors.supportsCredentials is not accepted; set cors.supports_credentials to a boolean.');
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
