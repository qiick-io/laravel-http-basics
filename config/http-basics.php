<?php

declare(strict_types=1);

/*
 * qiick/laravel-http-basics configuration.
 *
 * Every key is validated at boot and by `php artisan http-basics:check`; a key missing
 * from an older published copy takes the shipped default.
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
        'format' => env('HTTP_BASICS_ERROR_FORMAT', 'fleet'),
        /*
         * When set, RFC 9457 `type` is this base URI plus the `error` code.
         * Null keeps `about:blank` and HTTP reason-phrase titles.
         */
        'problem_type_base_uri' => env('HTTP_BASICS_PROBLEM_TYPE_BASE_URI'),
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
        'accept_from' => env('HTTP_BASICS_REQUEST_ID_ACCEPT_FROM', 'trusted_proxy'),
        /*
         * When TrustProxies is `*` / `**` (Cloud/Forge/Vapor), client ids are
         * still rejected unless this is true.
         */
        'trust_wildcard_proxies' => (bool) env('HTTP_BASICS_TRUST_WILDCARD_PROXIES', false),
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
        'max_header_bytes' => (int) env('HTTP_BASICS_LOCALE_MAX_HEADER_BYTES', 1024),
        'max_languages' => (int) env('HTTP_BASICS_LOCALE_MAX_LANGUAGES', 20),
    ],

    'security' => [
        'x_frame_options' => env('HTTP_BASICS_X_FRAME_OPTIONS', 'DENY'),
        'referrer_policy' => env('HTTP_BASICS_REFERRER_POLICY', 'strict-origin-when-cross-origin'),
        'permissions_policy' => env(
            'HTTP_BASICS_PERMISSIONS_POLICY',
            'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        ),
        'csp' => [
            /*
             * enforce | report-only | both. Not read from env, so a deploy cannot weaken
             * enforcement; a product rolling out a stricter policy edits its published config.
             */
            'mode' => 'enforce',
            'policy' => env('HTTP_BASICS_CSP'),
            'report_only_policy' => env('HTTP_BASICS_CSP_REPORT_ONLY'),
            'report_uri' => env('HTTP_BASICS_CSP_REPORT_URI'),
            /*
             * vite | strict. `strict` is the ASVS 5.0 Level 2 policy: the nonce below is
             * always on and `base-uri 'none'` replaces `base-uri 'self'`. Roll it out with
             * `mode` = report-only first.
             */
            'profile' => env('HTTP_BASICS_CSP_PROFILE', 'vite'),
            /*
             * Strict CSP (CSP3): a per-request nonce plus 'strict-dynamic' in the built
             * script-src, handed to Vite so its tags carry it; no 'unsafe-eval'. A policy
             * override (`policy` above) is used as written.
             */
            'nonce' => (bool) env('HTTP_BASICS_CSP_NONCE', false),
            /*
             * Hashes of allowed inline scripts, e.g. 'sha256-…' (base64). Needs `nonce`:
             * a hash makes browsers ignore 'unsafe-inline', so boot refuses one without it.
             *
             * @var list<string>
             */
            'script_hashes' => [],
        ],
        'hsts' => [
            'max_age_seconds' => (int) env('HTTP_BASICS_HSTS_MAX_AGE_SECONDS', 0),
            'include_subdomains' => (bool) env('HTTP_BASICS_HSTS_SUBDOMAINS', false),
            'preload' => (bool) env('HTTP_BASICS_HSTS_PRELOAD', false),
        ],
        // API and MCP routes keep the baseline headers without CSP or X-Frame-Options.
        // Not read from env, so a deploy cannot strip them.
        'baseline_on_api_routes' => true,
    ],

    'idempotency' => [
        'store' => env('HTTP_BASICS_IDEMPOTENCY_STORE', 'cache'),
        // Turn off when the product owns the database pruning schedule.
        'schedule' => true,
        'cache_store' => env('HTTP_BASICS_IDEMPOTENCY_CACHE_STORE'),
        'database' => [
            'connection' => env('HTTP_BASICS_IDEMPOTENCY_CONNECTION'),
            // The one model whose auth identifiers are eligible for subject export and erasure.
            // Null uses auth.providers.users.model, independent of the current guard.
            'subject_model' => null,
        ],
        'ttl_seconds' => (int) env('HTTP_BASICS_IDEMPOTENCY_TTL_SECONDS', 86400),
        'lock_ttl_seconds' => (int) env('HTTP_BASICS_IDEMPOTENCY_LOCK_TTL_SECONDS', 60),
        'max_handler_seconds' => (int) env('HTTP_BASICS_IDEMPOTENCY_MAX_HANDLER_SECONDS', 55),
        'stale_after_seconds' => (int) env('HTTP_BASICS_IDEMPOTENCY_STALE_AFTER_SECONDS', 60),
        /*
         * uuid | sf-string
         */
        'key_format' => env('HTTP_BASICS_IDEMPOTENCY_KEY_FORMAT', 'uuid'),
        'max_key_length' => 128,
        'max_body_bytes' => (int) env('HTTP_BASICS_IDEMPOTENCY_MAX_BODY_BYTES', 1048576),
        'max_response_bytes' => (int) env('HTTP_BASICS_IDEMPOTENCY_MAX_RESPONSE_BYTES', 1048576),
        /*
         * Header set on replayed responses (Stripe: Idempotent-Replayed: true).
         * Empty string or null disables it. Never stored in headers_json.
         */
        'replay_header' => env('HTTP_BASICS_IDEMPOTENCY_REPLAY_HEADER', 'Idempotent-Replayed'),
        /*
         * @var list<string>
         */
        'methods' => ['POST', 'PATCH'],
        'require_json' => true,
        'anonymous' => [
            'enabled' => (bool) env('HTTP_BASICS_IDEMPOTENCY_ANON_ENABLED', false),
            'secret' => env('HTTP_BASICS_IDEMPOTENCY_ANON_SECRET'),
            /*
             * Comma-separated: ip, user_agent, route
             *
             * @var list<string>
             */
            'components' => array_values(array_filter(array_map(
                static fn (string $part): string => trim($part),
                explode(',', (string) env('HTTP_BASICS_IDEMPOTENCY_ANON_COMPONENTS', 'ip,user_agent,route')),
            ))),
        ],
        'documentation_url' => env('HTTP_BASICS_IDEMPOTENCY_DOCS_URL'),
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
