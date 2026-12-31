<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Cors;

use Closure;
use Illuminate\Http\Request;
use Qiick\HttpBasics\Contracts\AllowedOriginsResolverContract;
use Qiick\HttpBasics\Http\VaryHeaderMerger;
use Symfony\Component\HttpFoundation\Response;

/**
 * @api Writes normalised `cors.allowed_origins` for the current request before HandleCors,
 * and puts the configured lists back once the response is built.
 *
 * Resolver output is passed through {@see OriginNormalizer}. Boot validation always
 * runs, but config can still change after boot and resolver data is runtime input, so
 * every credentialed request re-applies the guard here: wildcard origins and every
 * `allowed_origins_patterns` entry are dropped, whichever branch produced the origin list.
 * `cors.supports_credentials` is written back as a real boolean before HandleCors, because
 * Fruitcake would coerce the string `false` to true. Every camelCase alias in
 * {@see CorsConfigValidator::camelCaseAliases()} is removed for the request: Fruitcake
 * prefers those keys, so one added after boot would bypass the guard. Sets `Vary: Origin`
 * when the resolver overwrote the list, because the ACAO then depends on the request.
 * Origin enforcement (API-key gates) stays in the product (externa).
 */
final class ConfigureCorsMiddleware
{
    public function __construct(
        private AllowedOriginsResolverContract $origins,
        private OriginNormalizer $originNormalizer = new OriginNormalizer,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Workers with a shared configuration keep it between requests. Restore the
        // configured lists so the next request starts with its own origins.
        $originalOrigins = config('cors.allowed_origins');
        $originalOriginPatterns = config('cors.allowed_origins_patterns');
        $originalCredentials = config('cors.supports_credentials');
        $cors = config('cors');
        $originalCamelCaseAliases = is_array($cors)
            ? array_intersect_key($cors, CorsConfigValidator::camelCaseAliases())
            : [];

        try {
            return $this->handleWithRequestOrigins($request, $next);
        } finally {
            config([
                'cors.allowed_origins' => $originalOrigins,
                'cors.allowed_origins_patterns' => $originalOriginPatterns,
                'cors.supports_credentials' => $originalCredentials,
            ]);
            $this->replaceCamelCaseAliases($originalCamelCaseAliases);
        }
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    private function handleWithRequestOrigins(Request $request, Closure $next): Response
    {
        // Fruitcake stores this on a bool property. Without strict types, the string
        // `false` becomes true, so HandleCors must see a real boolean.
        $shouldSupportCredentials = config('cors.supports_credentials') === true;
        config(['cors.supports_credentials' => $shouldSupportCredentials]);
        $this->replaceCamelCaseAliases([]);
        $resolvedOrigins = $this->origins->origins($request);
        $didOverride = $resolvedOrigins !== null;

        if ($didOverride) {
            config(['cors.allowed_origins' => $this->normalizeOriginList($resolvedOrigins, $shouldSupportCredentials)]);
        }

        if ($shouldSupportCredentials) {
            // Defence in depth when boot validation was skipped or config mutated later.
            if (! $didOverride) {
                $configuredOrigins = config('cors.allowed_origins');

                config(['cors.allowed_origins' => $this->normalizeOriginList(is_array($configuredOrigins) ? $configuredOrigins : [], true)]);
            }

            config(['cors.allowed_origins_patterns' => []]);
        }

        $response = $next($request);

        if ($didOverride) {
            VaryHeaderMerger::add($response->headers, 'Origin');
        }

        return $response;
    }

    /**
     * Fruitcake prefers the camelCase aliases over the snake_case keys Laravel publishes.
     *
     * @param  array<mixed, mixed>  $aliases  the aliases to leave in place; every other alias is removed
     */
    private function replaceCamelCaseAliases(array $aliases): void
    {
        $cors = config('cors');

        if (! is_array($cors)) {
            return;
        }

        config(['cors' => array_diff_key($cors, CorsConfigValidator::camelCaseAliases()) + $aliases]);
    }

    /**
     * @param  array<mixed>  $origins
     * @return list<string>
     */
    private function normalizeOriginList(array $origins, bool $shouldSupportCredentials): array
    {
        $normalizedOrigins = [];

        foreach ($origins as $origin) {
            if (! is_string($origin)) {
                continue;
            }

            if (str_contains($origin, '*')) {
                if (! $shouldSupportCredentials) {
                    $normalizedOrigins[] = $origin;
                }

                continue;
            }

            $normalizedOrigin = $this->originNormalizer->normalize($origin);

            if ($normalizedOrigin !== null) {
                $normalizedOrigins[] = $normalizedOrigin;
            }
        }

        return array_values(array_unique($normalizedOrigins));
    }
}
