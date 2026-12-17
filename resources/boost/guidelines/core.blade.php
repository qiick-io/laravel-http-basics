## Qiick Laravel HTTP Basics

Shared request IDs, locale negotiation, security headers, error responses and write-route idempotency. Install with `composer require qiick/laravel-http-basics:1.0.0-beta.2` and publish `http-basics-config`. Run `php artisan http-basics:check` after any required migrations.

- Register the request ID, locale and security headers middleware globally so they also cover error responses.
- Apply `Qiick\HttpBasics\Idempotency\HandleIdempotencyMiddleware` per write route after throttle, authentication, scope and cost checks. Leave anonymous idempotency disabled unless deliberately configured.
- Resolve credential buckets and organisation UUIDs from trusted server state. Keep handlers atomic and share a lock-capable cache across workers.
- Use `HandleIdempotencyMiddleware::class.':replayable=false'` for routes that issue secrets. This still requires a key and claims the operation without retaining its response body.
