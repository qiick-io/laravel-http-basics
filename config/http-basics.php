<?php

declare(strict_types=1);

/*
 * qiick/laravel-http-basics configuration.
 *
 * Boot and `php artisan http-basics:check` validate deployment settings. Keys missing
 * from an older published copy take the shipped defaults.
 */

return [

    'migrations' => [
        /*
         * Load the package's idempotency migration during `php artisan migrate`.
         * null (the default) follows the idempotency store: the optional table is
         * created only when `idempotency.store` is `database` (F3: off means off).
         * true or false overrides that. Set false after publishing the migration with
         * `vendor:publish --tag=http-basics-migrations`, so only the product's copy runs.
         */
        'load' => env('HTTP_BASICS_MIGRATIONS_LOAD'),
    ],

    'errors' => [
        /*
         * fleet | problem_details
         * Chosen once per product (not per request). externa keeps fleet.
         */
        'format' => 'fleet',
        /*
         * When set, RFC 9457 `type` is this base URI plus the `error` code.
         * Null keeps `about:blank` and HTTP reason-phrase titles.
         * Boot requires an absolute https URI, or http when APP_ENV is local.
         */
        'problem_type_base_uri' => null,
    ],

    'uploads' => [
        'magic_signatures' => [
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
        /*
         * @var array<string, array<string, mixed>>
         */
        'contexts' => [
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
    ],

    'request_id' => [
        /*
         * Optional dual-write aliases into hidden Context (e.g. externa).
         * The id is always also stored in visible Context as `request_id`.
         *
         * @var list<string>
         */
        'hidden_context_keys' => ['http_basics.request_id'],
        /*
         * Boot requires a valid pattern with absolute anchors \A and \z.
         * Keep the default's requirement for at least one alphanumeric on override.
         */
        'accept_pattern' => '/\A(?=[A-Za-z0-9\-_.:]{8,128}$)(?=.*[A-Za-z0-9])[A-Za-z0-9\-_.:]+\z/D',
        /*
         * trusted_proxy | any | never
         */
        'accept_from' => 'trusted_proxy',
        /*
         * When TrustProxies is too wide to name a proxy (`*` / `**` on Cloud/Forge/Vapor,
         * `REMOTE_ADDR`, or a range shorter than /8 for IPv4 or /16 for IPv6), client ids
         * are still rejected unless this is true.
         */
        'trust_wildcard_proxies' => false,
        'outbound' => [
            /*
             * Empty = never propagate. Explicit ['*'] = all hosts (documented opt-in).
             * Comma-separated hosts in HTTP_BASICS_OUTBOUND_HOSTS.
             *
             * @var list<string>
             */
            'allowed_hosts' => array_values(array_filter(array_map(
                static fn (string $host): string => trim($host),
                explode(',', (string) env('HTTP_BASICS_OUTBOUND_HOSTS', '')),
            ))),
        ],
    ],

    // Paths shared by locale, error, idempotency and security middleware.
    'api_routes' => ['api', 'api/*', 'mcp', 'mcp/*'],

    'locale' => [
        /*
         * Empty → [app.locale, app.fallback_locale] (unique, non-empty).
         * Comma-separated override via HTTP_BASICS_SUPPORTED_LOCALES.
         *
         * @var list<string>
         */
        'supported' => array_values(array_filter(array_map(
            static fn (string $locale): string => trim($locale),
            explode(',', (string) env('HTTP_BASICS_SUPPORTED_LOCALES', '')),
        ))),
        'cookie' => 'locale',
        'fallback' => env('APP_FALLBACK_LOCALE', 'en'),
        /*
         * Left as the raw env value. Boot refuses a non-integer such as `12.9` or
         * `1e2`; an `(int)` cast would truncate those strings before validation.
         */
        'max_header_bytes' => env('HTTP_BASICS_LOCALE_MAX_HEADER_BYTES', 1024),
        'max_languages' => env('HTTP_BASICS_LOCALE_MAX_LANGUAGES', 20),
    ],

    // Customise security headers in this file or in application code.
    'security' => [
        'x_frame_options' => 'DENY',
        'referrer_policy' => 'strict-origin-when-cross-origin',
        'permissions_policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        'csp' => [
            /*
             * enforce | report-only | both. Not read from env, so a deploy cannot weaken
             * enforcement; a product rolling out a stricter policy edits its published config.
             */
            'mode' => 'enforce',
            'policy' => null,
            'report_only_policy' => null,
            'report_uri' => null,
            /*
             * vite | strict. `strict` is the ASVS 5.0 Level 2 policy: the nonce below is
             * always on and `base-uri 'none'` replaces `base-uri 'self'`. Roll it out with
             * `mode` = report-only first.
             */
            'profile' => 'vite',
            /*
             * Strict CSP (CSP3): a per-request nonce plus 'strict-dynamic' in the built
             * script-src, handed to Vite so its tags carry it; no 'unsafe-eval'. A policy
             * override (`policy` above) is used as written.
             */
            'nonce' => false,
            /*
             * Hashes of allowed inline scripts, e.g. 'sha256-…' (base64). Needs `nonce`:
             * a hash makes browsers ignore 'unsafe-inline', so boot refuses one without it.
             *
             * @var list<string>
             */
            'script_hashes' => [],
        ],
        'hsts' => [
            'max_age_seconds' => 0,
            'include_subdomains' => false,
            'preload' => false,
        ],
        // API and MCP routes keep the baseline headers without CSP or X-Frame-Options.
        // Not read from env, so a deploy cannot strip them.
        'baseline_on_api_routes' => true,
    ],

    'idempotency' => [
        'store' => env('HTTP_BASICS_IDEMPOTENCY_STORE', 'cache'),
        // Turn off when the product owns the database pruning schedule.
        'schedule' => true,
        // In deployed apps, use a shared store whose backend is isolated from application cache flushes.
        'cache_store' => env('HTTP_BASICS_IDEMPOTENCY_CACHE_STORE'),
        'database' => [
            'connection' => env('HTTP_BASICS_IDEMPOTENCY_CONNECTION'),
            // The one model whose auth identifiers are eligible for subject export and erasure.
            // Null uses auth.providers.users.model, independent of the current guard.
            'subject_model' => null,
        ],
        // Raw env values: boot refuses a truncated or scientific-notation integer.
        'ttl_seconds' => env('HTTP_BASICS_IDEMPOTENCY_TTL_SECONDS', 86400),
        'lock_ttl_seconds' => env('HTTP_BASICS_IDEMPOTENCY_LOCK_TTL_SECONDS', 60),
        'max_handler_seconds' => env('HTTP_BASICS_IDEMPOTENCY_MAX_HANDLER_SECONDS', 55),
        'stale_after_seconds' => env('HTTP_BASICS_IDEMPOTENCY_STALE_AFTER_SECONDS', 60),
        /*
         * uuid | sf-string
         */
        'key_format' => 'uuid',
        'max_key_length' => 128,
        'max_body_bytes' => env('HTTP_BASICS_IDEMPOTENCY_MAX_BODY_BYTES', 1048576),
        'max_response_bytes' => env('HTTP_BASICS_IDEMPOTENCY_MAX_RESPONSE_BYTES', 1048576),
        /*
         * Header set on replayed responses (Stripe: Idempotent-Replayed: true).
         * Empty string or null disables it. Never stored in headers_json.
         */
        'replay_header' => 'Idempotent-Replayed',
        /*
         * @var list<string>
         */
        'methods' => ['POST', 'PATCH'],
        'require_json' => true,
        'anonymous' => [
            'enabled' => false,
            'secret' => env('HTTP_BASICS_IDEMPOTENCY_ANON_SECRET'),
            /*
             * Required when enabled: ip. Optional: user_agent, route.
             *
             * Keep `ip`: without it every anonymous client of a route shares one
             * bucket, and anyone who learns a key gets the stored response replayed.
             *
             * @var list<string>
             */
            'components' => ['ip', 'user_agent', 'route'],
        ],
        // Absolute https URI, or http when APP_ENV is local. Null omits the field.
        'documentation_url' => null,
        /*
         * @var list<string>
         */
        'replay_headers' => [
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
        /*
         * @var list<string>
         */
        'denied_replay_headers' => [
            'Authorization',
            'Proxy-Authenticate',
            'Set-Cookie',
            'X-Api-Key',
            'X-Api-Secret',
            'X-Webhook-Signature',
        ],
    ],

];
