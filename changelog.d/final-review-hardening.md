### Security

- **CORS camelCase keys.** The provider now refuses to boot when `config/cors.php` holds any camelCase key Fruitcake reads before its snake_case key (`allowedOrigins`, `allowedOriginsPatterns`, `allowedMethods`, `allowedHeaders`, `exposedHeaders`, `supportsCredentials`, `maxAge`). Before, only `supportsCredentials` was refused, so `allowedOrigins: ['*']` or `allowedOriginsPatterns: ['#.*#']` passed boot and reflected any origin with credentials. `ConfigureCorsMiddleware` also removes every camelCase key for the request, so the resolver's origins reach `HandleCors`.
- **Data export errors.** `HttpBasicsExporter::export()` replaces a database error with a `RuntimeException` that names only the exception class and code, so the user id and public UUIDs in the query bindings no longer reach logs.
- **Anonymous idempotency secret.** `AnonymousBucketResolver` marks the secret `#[\SensitiveParameter]` and keeps it outside the instance, so `var_dump()`, `print_r()`, `var_export()`, `dump()`, `dd()` and `serialize()` no longer show it. An unserialized copy refuses to build a bucket.
- **Subject identifiers in stack traces.** `HttpBasicsExporter::export()` and `HttpBasicsEraser::erase()` mark the user id and the public and free-text identifiers `#[\SensitiveParameter]`.

### Changed

- **Public API page.** `docs/public-api.md` names the public constants, the request attributes and the `request_id` Context key, the public properties of the data classes, and the `http-basics::errors.titles.<code>` translation group.

### Upgrade notes

- Rename any camelCase key in `config/cors.php` to its snake_case form (`allowedOrigins` to `allowed_origins`, and so on) before you upgrade: the app no longer boots with one. The error message names the key to use.
