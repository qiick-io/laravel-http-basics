# Upgrading

The first release candidate freezes the public API and schema.
Check these notes before upgrading between betas.

## 1.0.0-rc.11

From `1.0.0-rc.10`, run `composer update qiick/laravel-http-basics`.
No configuration changes or database migrations are required. Run
`php artisan http-basics:check` before you deploy.

Native PHP serialization throws for `IdempotencyClaimData`, `ReplayableResponseData`
and an `InMemoryIdempotencyStore` with records. Custom stores that serialize the
DTOs should persist an explicit field array in protected storage and reconstruct
the DTO when reading it. Store failures omit raw backend exception causes.

JSON encoding of `IdempotencyClaimData` now returns only `outcome` and `scope`.
`ReplayableResponseData` returns only `status`. Logging formatters that honor
`JsonSerializable` use the same fields. Read the public properties directly if a
custom store needs the original values for persistence.

## 1.0.0-rc.10

From `1.0.0-rc.9`, run `composer update qiick/laravel-http-basics`.
No database migrations are required. Run `php artisan http-basics:check`
before you deploy.

The provider now refuses to boot when `config/cors.php` holds a camelCase key
(`allowedOrigins`, `allowedOriginsPatterns`, `allowedMethods`, `allowedHeaders`,
`exposedHeaders`, `supportsCredentials` or `maxAge`). Rename each one to the
snake_case key Laravel publishes; the error message names the key to use.

`AnonymousBucketResolver` can no longer be serialized. Build it from the container
instead of caching or queueing an instance.

## 1.0.0-rc.9

From `1.0.0-rc.8`, run `composer update qiick/laravel-http-basics`.
No configuration changes or database migrations are required. Run
`php artisan http-basics:check` before you deploy.

With `app.debug` off, API 404 responses rendered by `ExceptionErrorCodeAugmenter`
use `Not Found` for Laravel's default missing-model and missing-enum-case
messages. This applies to `message` in fleet JSON and `detail` in Problem
Details. With debug on, Laravel's original diagnostic message is preserved.
Clients can continue to match on the stable `not_found` code.

To send a custom public message, throw a `NotFoundHttpException` with that
message or return it from a Laravel exception render callback. Use public text
that differs from the original binding exception message.

## 1.0.0-rc.8

From `1.0.0-rc.7`, run `composer update qiick/laravel-http-basics`.
No configuration changes or database migrations are required. Run
`php artisan http-basics:check` before you deploy.

Product middleware can now call the public
[`VaryHeaderMerger::add()`](./docs/public-api.md#qiickhttpbasicshttp) with
a response's header bag and a request header field name. Existing callers can
keep the same call. The method trims the supplied field name and leaves the
response untouched if it is blank.

Both idempotency stores now look for a completed response before checking the
seal. If reading the record for a sealed key fails, the request returns
`503 idempotency_unavailable` with `Retry-After`. The same failure returned
`409 idempotency_not_replayable` in rc.7. Clients can retry after the indicated
delay using the same key.

## 1.0.0-rc.7

From `1.0.0-rc.6`, run `composer update qiick/laravel-http-basics`.
No database migration is required. Run `php artisan http-basics:check` before
you deploy.

- `php artisan http-basics:check` now warns when idempotency uses the default
  cache. Laravel's `cache:clear` and `optimize:clear` can erase its retry state.
  Configure a dedicated store with isolated backing storage and use the database
  adapter where replay records must survive cache clears. Before changing
  either store, let in-flight writes finish and drain existing retry keys for
  `ttl_seconds` after the last write. See [Deploying with idempotency](./README.md#deploying-with-idempotency).
- When anonymous idempotency is enabled, boot and `http-basics:check` now
  reject a components list without `ip`. Include it so clients on the same route
  do not all share a single bucket. Adding it changes the bucket and makes existing
  anonymous keys unreachable. Let in-flight anonymous writes finish and drain
  their retry keys before switching, as with a secret rotation.
- The upload hard floor now rejects shell, Python, Perl, Ruby, DOS batch and
  JavaScript MIME types, as well as position-independent executables. These
  types are refused even in an open upload context because the filename alone
  cannot identify executable content.
- The Vite CSP builder now ignores malformed development origins from the hot
  file because the host is included in CSP source lists. If your dev server is
  no longer included in the policy, regenerate the hot file with an HTTP(S)
  URL using an ASCII hostname or an IP address (with brackets for IPv6).

## 1.0.0-rc.6

From `1.0.0-rc.5`, run `composer update qiick/laravel-http-basics`.
No database migration is required. Run `php artisan http-basics:check` before
you deploy.

- On the database store, a response with a replay header that is not valid UTF-8
  is now stored with `schema_version = 2` and replayed. No migration is needed.
  Earlier release candidates answer `idempotency_not_replayable` for these rows,
  for example during a rolling deploy or after a rollback.
- Boot and `http-basics:check` now also refuse an `api_routes` entry of spaces
  only and a `request_id.outbound.allowed_hosts` entry with a trailing dot, such
  as `example.com.`. Remove blank entries from `api_routes` and the trailing dot
  from hosts in `HTTP_BASICS_OUTBOUND_HOSTS`, or the app does not boot. Run
  `php artisan http-basics:check` before you deploy: it names the key.
- More retries now answer `409 idempotency_not_replayable` instead of running the
  handler again: on the cache store when the record cannot be read after the
  handler ran, and on the database store when the response headers cannot be
  encoded.
- If the app binds its own `CredentialBucketResolverContract`, check that it
  returns an identifier of the credential and never the token itself. The bucket
  is stored in clear in the record and in cache keys, and the data export returns
  it. After you change the bucket, stored records no longer match, so a retry of
  a request from before the change runs again.

## 1.0.0-rc.5

From `1.0.0-rc.4`, run `composer update qiick/laravel-http-basics`.
No database migration is required. Run `php artisan http-basics:check` before
you deploy.

- Boot and `http-basics:check` now refuse these values, which earlier candidates
  ignored: `security.x_frame_options` other than `DENY` or `SAMEORIGIN`,
  `api_routes` that is not a non-empty list of strings, negative limits in
  `uploads.contexts`, and `request_id.outbound.allowed_hosts` entries that can
  never match, such as `*.example.com` or `http://api.example.com`. List each
  host in `HTTP_BASICS_OUTBOUND_HOSTS` by name.
- If the app trusts proxies with `REMOTE_ADDR`, or with a range shorter than
  `/8` for IPv4 or `/16` for IPv6, inbound `X-Request-Id` values are no longer
  accepted from them. List the real proxy addresses, or set
  `http-basics.request_id.trust_wildcard_proxies` to `true`. Local IPv6 ranges
  (`fc00::/7`, `fe80::/10`) stay trusted.
- The idempotency fingerprint changes for JSON objects and query strings with
  numeric names, such as `{"9": 1, "10": 2}`. A retry of such a request that was
  first sent before the upgrade answers `422 idempotency_payload_mismatch` until
  its record expires (24 hours by default). It is never run twice.
- On the database store, a response body with a NUL byte is now stored as base64.
  Earlier release candidates answer `idempotency_not_replayable` for these rows,
  for example during a rolling deploy or after a rollback.
- `HttpBasicsEraser` commits every 250 records. After a failed erasure, some
  records of the subject may already be erased: call `erase()` again until it
  returns. The report and `SubjectErasedEvent` of the last run count only the
  records that were left. Call it outside a transaction for a subject with many
  records.
- If the app copied the `shouldRenderJsonWhen` recipe from the README, add
  `'api'` to its list. Without it, `GET /api` answers an HTML 404.
- If your app caches in its database, set the driver of that store in
  `config/cache.php` from `database` to `deadlock-retrying-database`. Without
  it, throttled endpoints can answer 500 under parallel requests on MySQL and
  SQLite. Tables, keys and `CACHE_STORE` stay the same. See
  [the README](./README.md#database-cache-store-for-rate-limits-opt-in).
  Before you roll back to an earlier candidate, set the driver back to
  `database`: the other driver does not exist there, and every cache read throws.

## 1.0.0-rc.4

From `1.0.0-rc.3`, run `composer update qiick/laravel-http-basics`.
No database migration is required.

- Zero-padded decimal config values that earlier candidates accepted stay
  valid.
- `Accept-Language` negotiation combines every field line and applies both
  configured limits to the combined value. A wildcard prefers an eligible
  default locale and honours `q=0` exclusions.
- Rate-limit middleware keeps the numeric policy name when reused after an
  unlimited named limiter or a named limiter that returns a response.
- Deprecation documentation links accept existing underscore hosts and
  reject malformed URLs, including port zero and incomplete percent
  escapes.
- Data-subject exports read from the writer so replica lag cannot omit
  recent rows.
- Fleet and Problem Details responses keep Symfony JSON exception payloads.
  When the JSON is unreadable the existing bodyless fallback still applies.

## 1.0.0-rc.3

From `1.0.0-rc.2`, run `composer update qiick/laravel-http-basics`.
No database migration is required.

- Boolean keys (`request_id.trust_wildcard_proxies`, `security.csp.nonce`,
  `security.hsts.include_subdomains`, `security.hsts.preload`,
  `security.baseline_on_api_routes`, `idempotency.schedule`,
  `idempotency.require_json`, `idempotency.anonymous.enabled`) and
  `cors.supports_credentials` must be PHP `true` or `false`. The strings
  `'false'` and `'true'` now fail boot: PHP casts `'false'` to `true`.
- `locale.max_header_bytes` and `locale.max_languages` must be greater than 0.
- Security header strings cannot contain CR, LF or other controls. CSP
  `report_uri` also cannot contain `;` or `,`.
- `idempotency.replay_header` must be an HTTP header name (`Idempotent-Replayed`
  is the default). A value with a space fails boot. Set it blank or null to
  turn the replay header off.
- Outbound `allowed_hosts` may list IPv6 as `::1`, `[::1]` or `[::1]:8443`.
  Equivalent spellings such as `0:0:0:0:0:0:0:1` match. Brackets are only
  valid around an IPv6 address, not around a DNS name. A request host such
  as `[api.example]` does not match `api.example`.
- Pagination helpers accept `config('app.url')` with a bracketed IPv6 host.
- Integer keys such as `locale.max_languages` and `idempotency.ttl_seconds`
  must be integers or decimal integer strings (`45`). Values such as `12.9`
  and `1e2` fail boot. The shipped config no longer casts those environment
  variables with `(int)`, because Laravel `env()` returns a string and the
  cast would turn `12.9` into `12` before boot. If `config/http-basics.php`
  was published from an earlier release, remove the legacy `(int)` and
  `(bool)` casts from that file, then rebuild the config cache with
  `php artisan config:cache`. After `config:cache`, boot reads the cached
  values, not the live environment.
- String keys such as `locale.cookie` and `security.x_frame_options` must be
  strings. Optional string keys such as `security.csp.policy`,
  `idempotency.cache_store` and `idempotency.replay_header` must be a string
  or null. A present value of another type fails boot instead of being ignored.
- `errors.problem_type_base_uri` and `idempotency.documentation_url` must be
  absolute `https` URIs. `http` is accepted only when `APP_ENV` is `local`.
  The value must be a valid absolute URL with a port from 1 to 65535.
  A `%` that is not followed by two hex digits fails boot.
- `cors.supports_credentials` must stay a real boolean. The CORS middleware
  writes that boolean before HandleCors so a leftover string cannot turn
  credentials on. Do not set `cors.supportsCredentials`: Fruitcake prefers
  that alias, and boot refuses it.

## 1.0.0-rc.2

From `1.0.0-rc.1`, run `composer update qiick/laravel-http-basics`.

**Export row shape.** `HttpBasicsExporter` returns the `metadata` cell as one
compact JSON string (or `null`) instead of a nested object, so every exported
cell is a scalar or `null`. Decode it with `json_decode()` where the product
reads its keys, and check Excubia or any other consumer of the personal-data
download. Nothing else about the export changes.

The remaining notes in this section apply to an app that is not yet on
`1.0.0-rc.1`.

This release removes the beta compatibility aliases before the first stable tag,
freezes the idempotency schema and adds the F37 export contract. Update imports,
type hints, published keys and environment variables. The previous class names
below no longer resolve: a product class must implement and type-hint a current
name, and a container binding made under a previous name is no longer used.

### Upgrading from a beta

Published betas are disposable. The create migration changed in place, so
`migrate` on its own leaves the old `idempotency_records` table in place.
`php artisan http-basics:check` reports drift on the configured database
idempotency connection. Cache-backed installs that leave the table uninstalled
can skip this rebuild.

1. Verify the target is your beta database. Stop traffic and workers that can
   write idempotency records, then take a backup.
2. Before deleting records, allow the full idempotency retention window to
   pass with those writers stopped. Use the same drain with the cache adapter
   because the derived bucket forms changed. Deleting the rows discards response
   replays, in-flight claims and erasure tombstones. A retry whose record was
   lost can run the operation again.
3. If you published the migration, replace its old copy with the current
   `http-basics-migrations` copy. Drop only `idempotency_records` and remove only
   the ledger entry for the copy that ran. A beta publish may have used its
   publish timestamp in the basename. Remove that obsolete migration file
   before publishing the replacement.
   Run `php artisan migrate` with `--path` pointing to the current
   `2026_11_22_000001_create_idempotency_records_table.php` in the vendor or
   published migrations directory. Pass `--database=<connection>` for a
   non-default idempotency connection. On a wholly
   disposable local database, `php artisan migrate:fresh --seed` is also an
   option and deletes every table on that connection.
4. Run `php artisan http-basics:check` before reopening traffic.

### Versioned digests

`idempotency_records.key_hash` and `fingerprint` now name their version and algorithm
(`v2:sha256:<hex>`) and are `varchar(255)`, like `bucket`, so a tagged SHA-512 fits.
Rebuild the table as described above. **Deploy every instance at once and never
roll back across this release:**
previous betas look up the bare digest and would miss a live claim, running its
operation again. A row or a fingerprint in a form this release cannot read is refused,
never run again. Erasure now leaves a tombstone, keyed with `APP_KEY`, until the row
expires instead of deleting it; keep a rotated key in `APP_PREVIOUS_KEYS` for
`ttl_seconds`. A custom caller of `IdempotencyStoreContract` may keep passing untagged
fingerprints; a value starting with `v<n>:` must be in the current form. Later format
changes roll out reader first: see [docs/stored-formats.md](docs/stored-formats.md).

### Pre-RC contract changes

Update the imports and container bindings below. Names are relative to
`Qiick\HttpBasics`. The wire error codes and middleware alias options are unchanged.

| Previous | Current |
| --- | --- |
| `Idempotency\IdempotencyRejection` | `Idempotency\IdempotencyRejectionException` |
| `Uploads\SafeUpload` | `Uploads\SafeUploadRule` |
| `Idempotency\IdempotencyClaim` | `Idempotency\IdempotencyClaimData` |
| `Idempotency\IdempotencyContext` | `Idempotency\IdempotencyContextData` |
| `Idempotency\IdempotencyScope` | `Idempotency\IdempotencyScopeData` |
| `Idempotency\ReplayableResponse` | `Idempotency\ReplayableResponseData` |
| `RequestId\RequestId` | `RequestId\RequestIdData` |
| `Locale\LocaleResolution` | `Locale\LocaleResolutionData` |
| `Uploads\ValidatedUpload` | `Uploads\ValidatedUploadData` |
| `Security\SecurityHeadersPolicy` | `Security\SecurityHeadersPolicyData` |
| `Contracts\ErrorRendererContract` | `Contracts\IdempotencyErrorRendererContract` |
| `Idempotency\JsonErrorRenderer` | `Errors\JsonErrorRenderer` |
| `Cors\AllowedOriginsResolverContract` | `Contracts\AllowedOriginsResolverContract` |
| `Errors\ErrorCodeResolverContract` | `Contracts\ErrorCodeResolverContract` |
| `Errors\ExceptionRespondBinderContract` | `Contracts\ExceptionRespondBinderContract` |
| `Errors\ProblemInstanceResolverContract` | `Contracts\ProblemInstanceResolverContract` |
| `Security\CspNonceProviderContract` | `Contracts\CspNonceProviderContract` |
| `Security\CspPolicyBuilderContract` | `Contracts\CspPolicyBuilderContract` |
| `Uploads\MalwareScannerContract` | `Contracts\MalwareScannerContract` |
| `Uploads\UploadPolicyContract` | `Contracts\UploadPolicyContract` |
| `Uploads\UploadPolicyResolverContract` | `Contracts\UploadPolicyResolverContract` |

- Move published `locale.api_routes` to the top-level `api_routes` key.
- Read `ValidatedUploadData::$contentDigest` and persist its
  `$contentDigestAlgorithm` alongside it. The digest is still SHA-256.
- Implement only `scanPath()` for `MalwareScannerContract`. Use the
  `http-basics:prune-idempotency` command or `IdempotencyRecord` with
  `model:prune` in place of `DatabaseIdempotencyStore::pruneExpired()`.
  Tests can use `DateTimeImmutable` directly in place of the removed `FixedClock`.
- The middleware's named `retryAfterSeconds` constructor argument is now
  `staleAfterSeconds`. The stale window must cover the handler budget and still
  determines the 503 `Retry-After` value.
- Set `idempotency.database.subject_model` if your subject model is not defined
  as `auth.providers.users.model`. Other principal classes need a trusted credential
  UUID for export and erasure. Supply the immutable organisation UUID for
  organisation-scoped writes.
- On `replayable=false` routes, configure a credential bucket as on other
  idempotent routes. A successful response leaves a seal and retries return 409.

### Renamed types

Interfaces now carry the `Contract` suffix:

| Previous | Current |
| --- | --- |
| `CredentialBucketResolver` | `CredentialBucketResolverContract` |
| `DefaultLocaleResolver` | `DefaultLocaleResolverContract` |
| `ErrorRenderer` | `ErrorRendererContract` |
| `IdGenerator` | `IdGeneratorContract` |
| `IdempotencyStore` | `IdempotencyStoreContract` |
| `SupportedLocales` | `SupportedLocalesContract` |
| `TrustedProxyDetector` | `TrustedProxyDetectorContract` |
| `AllowedOriginsResolver` | `AllowedOriginsResolverContract` |
| `ErrorCodeResolver` | `ErrorCodeResolverContract` |
| `ExceptionRespondBinder` | `ExceptionRespondBinderContract` |
| `ProblemInstanceResolver` | `ProblemInstanceResolverContract` |
| `CspNonceProvider` | `CspNonceProviderContract` |
| `CspPolicyBuilder` | `CspPolicyBuilderContract` |
| `MalwareScanner` | `MalwareScannerContract` |
| `UploadPolicy` | `UploadPolicyContract` |
| `UploadPolicyResolver` | `UploadPolicyResolverContract` |

Enums now carry the `Enum` suffix:

| Previous | Current |
| --- | --- |
| `ClaimOutcome` | `ClaimOutcomeEnum` |
| `CspMode` | `CspModeEnum` |
| `ErrorCode` | `ErrorCodeEnum` |
| `IdempotencyKeyFormat` | `IdempotencyKeyFormatEnum` |
| `LocaleSource` | `LocaleSourceEnum` |
| `MismatchMode` | `MismatchModeEnum` |
| `RequestIdAcceptFrom` | `RequestIdAcceptFromEnum` |
| `RequestIdSource` | `RequestIdSourceEnum` |
| `ScanResult` | `ScanResultEnum` |

Other renamed classes: `ErrorCodeAugmentor` → `ErrorCodeAugmenter`,
`MachineDoorClassifier` → `ApiRouteClassifier`, `MachineDoorJson` →
`ApiRouteJson`, and `FleetErrorRenderer` → `JsonErrorRenderer`. "Machine door"
is now called an API route everywhere; the route patterns themselves are
unchanged. The classifier method `isMachineDoor()` is now `isApiRoute()`, and
named classifier arguments changed with their classes:
`LocaleNegotiator` `$doors` → `$apiRoutes`,
`HandleIdempotencyMiddleware` `$machineDoors` → `$apiRoutes`, and
`ExceptionErrorCodeAugmenter` (constructor and `callback()`) `$machineDoors`
→ `$apiRoutes`.

`ApiRouteClassifier::isMachineDoor()` is removed; use `isApiRoute()`.
`IdempotencyRejection::idempotencyErrorCode()` is removed; use `fleetErrorCode()`.
Move product bindings to the current names, for example:

```php
use Qiick\HttpBasics\Contracts\MalwareScannerContract;

$this->app->singleton(MalwareScannerContract::class, ProductMalwareScanner::class);
```

`SecurityHeadersPolicy` public properties: `$enabled` → `$isEnabled`,
`$cspNonce` → `$shouldIssueCspNonce`, `$hstsIncludeSubdomains` →
`$shouldIncludeHstsSubdomains`, `$hstsPreload` → `$shouldPreloadHsts`,
`$baselineOnMachineDoors` → `$shouldApplyBaselineOnApiRoutes`,
`$hstsMaxAge` → `$hstsMaxAgeSeconds`, and `$machineDoorPatterns` →
`$apiRoutePatterns`. All seven names changed as constructor arguments too.

Boolean constructor arguments renamed with their properties:
`HandleIdempotencyMiddleware` `$anonymousEnabled` → `$isAnonymousEnabled` and
`$requireJson` → `$shouldRequireJson`; `ConfigTrustedProxyDetector`
`$trustWildcardProxies` → `$shouldTrustWildcardProxies`. Private helper
arguments now use the same `should…` form (`$shouldSupportCredentials` in
`ConfigureCorsMiddleware`, `$shouldCallerWin` in `RequestIdPropagator`). Positional
construction is unchanged; only named arguments need updating.

### Renamed configuration

| Current key or variable | Previous name |
| --- | --- |
| `locale.api_routes` | `locale.machine_doors` |
| `security.baseline_on_api_routes` | `security.baseline_on_machine_doors` |
| `security.hsts.max_age_seconds` | `security.hsts.max_age` |
| `HTTP_BASICS_BASELINE_ON_API_ROUTES` | `HTTP_BASICS_BASELINE_ON_API` |
| `HTTP_BASICS_HSTS_MAX_AGE_SECONDS` | `HTTP_BASICS_HSTS_MAX_AGE` |
| `HTTP_BASICS_IDEMPOTENCY_TTL_SECONDS` | `HTTP_BASICS_IDEMPOTENCY_TTL` |
| `HTTP_BASICS_IDEMPOTENCY_LOCK_TTL_SECONDS` | `HTTP_BASICS_IDEMPOTENCY_LOCK_TTL` |
| `HTTP_BASICS_IDEMPOTENCY_MAX_HANDLER_SECONDS` | `HTTP_BASICS_IDEMPOTENCY_MAX_HANDLER` |
| `HTTP_BASICS_IDEMPOTENCY_STALE_AFTER_SECONDS` | `HTTP_BASICS_IDEMPOTENCY_STALE_AFTER` |

Rename the keys in a published `config/http-basics.php` and the variables in the
product's `.env`. The previous names are no longer read; the defaults, accepted
values and runtime behaviour are identical. Clear the config cache after
changing either source.

`http-basics.idempotency.database.table` and `HTTP_BASICS_IDEMPOTENCY_TABLE` are
removed: the published migration and every store, command and eraser now use the
fixed table `idempotency_records`. Only `http-basics.idempotency.database.connection`
(`HTTP_BASICS_IDEMPOTENCY_CONNECTION`) remains configurable.

### Security headers are configured in code

The package reads no environment variables for security headers. Customise them
only in published `config/http-basics.php` or in application code. The package
ships enforced CSP and API baseline headers by default. CSP modes are
`enforce`, `report-only` and `both`.

Replace the following `env()` calls in an existing published config with literal
settings, then remove the corresponding entries from `.env`.

| Previous variable | Published config key under `http-basics` | Default |
| --- | --- | --- |
| `HTTP_BASICS_X_FRAME_OPTIONS` | `security.x_frame_options` | `DENY` |
| `HTTP_BASICS_REFERRER_POLICY` | `security.referrer_policy` | `strict-origin-when-cross-origin` |
| `HTTP_BASICS_PERMISSIONS_POLICY` | `security.permissions_policy` | `camera=(), microphone=(), geolocation=(), payment=(), usb=()` |
| `HTTP_BASICS_CSP_MODE` | `security.csp.mode` | `enforce` |
| `HTTP_BASICS_CSP` | `security.csp.policy` | `null` |
| `HTTP_BASICS_CSP_REPORT_ONLY` | `security.csp.report_only_policy` | `null` |
| `HTTP_BASICS_CSP_REPORT_URI` | `security.csp.report_uri` | `null` |
| `HTTP_BASICS_CSP_PROFILE` | `security.csp.profile` | `vite` |
| `HTTP_BASICS_CSP_NONCE` | `security.csp.nonce` | `false` |
| `HTTP_BASICS_HSTS_MAX_AGE_SECONDS` | `security.hsts.max_age_seconds` | `0` |
| `HTTP_BASICS_HSTS_SUBDOMAINS` | `security.hsts.include_subdomains` | `false` |
| `HTTP_BASICS_HSTS_PRELOAD` | `security.hsts.preload` | `false` |
| `HTTP_BASICS_BASELINE_ON_API_ROUTES` | `security.baseline_on_api_routes` | `true` |

Remove `HTTP_BASICS_SECURITY_ENABLED` and `security.enabled`. Remove the
`isEnabled:` argument from direct `SecurityHeadersPolicyData` construction and
replace any `CspModeEnum::Off` reference with an appropriate supported mode.

### Other config-only settings

Move request ID trust (`request_id.accept_from`, `request_id.trust_wildcard_proxies`),
the error response format and type URI (`errors.format`, `errors.problem_type_base_uri`),
and idempotency behaviour (`idempotency.key_format`, `idempotency.replay_header`,
`idempotency.anonymous.enabled`, `idempotency.anonymous.components` and
`idempotency.documentation_url`) to literal values in published config. Remove
the old `HTTP_BASICS_REQUEST_ID_ACCEPT_FROM`, `HTTP_BASICS_TRUST_WILDCARD_PROXIES`,
`HTTP_BASICS_ERROR_FORMAT`, `HTTP_BASICS_PROBLEM_TYPE_BASE_URI`,
`HTTP_BASICS_IDEMPOTENCY_KEY_FORMAT`, `HTTP_BASICS_IDEMPOTENCY_REPLAY_HEADER`,
`HTTP_BASICS_IDEMPOTENCY_ANON_ENABLED`, `HTTP_BASICS_IDEMPOTENCY_ANON_COMPONENTS`
and `HTTP_BASICS_IDEMPOTENCY_DOCS_URL` variables and calls. Keep the anonymous
bucket secret in its existing secret source. Rebuild the config cache with
`php artisan config:cache` after updating the published file.

### Frozen idempotency schema

The `create_idempotency_records_table` migration now carries the 1.0 schema. Every
date column is `dateTime` (never MySQL `TIMESTAMP`) and has no database default;
`created_at` and `updated_at` are NOT NULL and written as UTC from PHP.
`organisation_id` is indexed, case-exact identifiers keep their NO PAD binary
collation on MySQL and MariaDB, and `request_id` remains `string(128)`. The
migration now loads during `migrate` when the idempotency store is `database`;
`http-basics.migrations.load` (`HTTP_BASICS_MIGRATIONS_LOAD`) set to `true` or
`false` overrides that, and a product on the cache store gets no table. Set it to
`false` when the product publishes its own copy. The publish command now keeps
the package basename `2026_11_22_000001_create_idempotency_records_table.php`
even with `--force`. Remove any previously re-dated beta copy from the app's
migration directory before republishing for a disposable database:

```bash
php artisan migrate:fresh --seed
```

If the table and migration ledger already use the frozen basename, publishing
does not schedule the migration again. To retain live rows under a re-dated
ledger entry, keep the already-applied app migration and reconcile the table
with [the reference schema](./docs/reference-schema.md) before introducing the
frozen basename. After 1.0 migrations are forward-only.

### Data export

`Qiick\HttpBasics\Export\HttpBasicsExporter` is now part of the public API. An
export orchestrator resolves it from the container without arguments and calls
`export($userId, $userPublicId, $publicIds, $organisationId)`. It returns the
same stores as the eraser's report (`idempotency_records` and `cache:<name>`),
read-only and JSON-encodable. Every row is marked `observed`: this package holds
operational metadata, not data the person provided under consent or contract.
Full rows cover claims the person owns; a claim matched only by their credential
is returned as a reference. For 1.0, timestamps are ISO 8601 UTC strings with
a `Z` suffix and fractional seconds truncated. Every cell is a scalar or `null`:
`metadata` is one compact JSON string or `null` (it was a nested object in
`1.0.0-rc.1`), so a consumer decodes that member to read its keys. Excubia
includes this export in its personal-data download, so the `metadata` cell in
those downloads changes from an object to a JSON string.
See [docs/public-api.md](./docs/public-api.md) for the shape.

### Non-JSON idempotency and upload limits

If `idempotency.require_json` is `false`, drain writes for the configured
idempotency retention window before deploying. Non-JSON fingerprints now cover
form fields, file bytes and raw request data. Live beta fingerprints for these
requests differ and return a payload mismatch. JSON fingerprints retain their
existing material.

Upload contexts accept integers and decimal integer strings for `max_bytes`,
`max_uncompressed_ratio` and `max_uncompressed_bytes`. Use a list of strings
for each allowlist and boolean values for archive and SVG options. Invalid
settings now stop boot and identify the affected key.

## 1.0.0-beta.2

Run `composer require qiick/laravel-http-basics:1.0.0-beta.2`. There is no schema change.
`security.csp.profile` is new and defaults to `vite`, which sends the same policy as
before. A published `config/http-basics.php` without the key keeps working on `vite`.

On beta.2, adopt the ASVS 5.0 Level 2 policy as follows. On the current branch, use the config-only settings above.

1. Add the key to the `security.csp` block of your published `config/http-basics.php`.
   Laravel merges package config one level deep, so a published `security` block hides
   the package's new key, and `HTTP_BASICS_CSP_PROFILE` alone is never read:

   ```php
   'profile' => env('HTTP_BASICS_CSP_PROFILE', 'vite'),
   ```

2. Remove `HTTP_BASICS_CSP` and `HTTP_BASICS_CSP_REPORT_ONLY` (boot refuses them with the
   strict profile). Give every executable inline script the request nonce or a hash,
   and use full page loads where a route sends its own policy (see the README).
3. Set `HTTP_BASICS_CSP_PROFILE=strict`, and `security.csp.mode` to `report-only` in the published config, rebuild
   the config cache (`php artisan config:cache`), and run `php artisan http-basics:check`.
4. Check a page's response: `Content-Security-Policy-Report-Only` must hold
   `'strict-dynamic'` and `base-uri 'none'`. Fix what the reports show.
5. Set `security.csp.mode` back to `enforce`, rebuild the config cache again
   (`php artisan config:cache`), and check that a page's response now carries
   `Content-Security-Policy` with `'strict-dynamic'` and `base-uri 'none'`. Only the
   enforced policy meets ASVS 3.4.3.

The strict profile turns the nonce on by itself. Under it, a CSP header another
middleware set on the response no longer switches the package's policy off; a route that
needs its own policy sets `SecurityHeaderBuilder::KEEP_RESPONSE_CSP_ATTRIBUTE`.

## First beta

After the first tag appears on Packagist, run
`composer require qiick/laravel-http-basics:1.0.0-beta.1`.
Commit the resulting Composer lock file and keep the product's minimum stability
at stable. Publish `http-basics-config` to manage the package values in the product.
Run `php artisan http-basics:check` as a preflight after config caching and any
product-owned migrations.

### Product wiring

1. In `bootstrap/app.php`, prepend `AssignRequestIdMiddleware` outermost
   and prepend `SetSecurityHeadersMiddleware`. Keep the product's trusted proxy
   configuration and select which hops can supply request IDs. Set any hidden
   Context aliases and opt in to outbound propagation only for approved hosts.
2. Put `SetLocaleMiddleware` after cookies and session in the web group and
   apply it to API routes. Bind `SupportedLocalesContract` and
   `DefaultLocaleResolverContract` when the product derives them from its own settings.
   Choose global registration for API route errors that occur before routing
   and verify web cookie and session locale behavior in the resulting stack.
3. Carry the existing CSP, framing, permissions, referrer and HSTS policy into
   `config/http-basics.php`. Keep product CSP directives through `CspPolicyBuilder`
   where needed. If enforcing a nonce policy, share the same request nonce with
   Vite and inline scripts. For public API CORS, merge the header catalogs into
   `config/cors.php`, list credentialed origins and headers explicitly, and
   put `ConfigureCorsMiddleware` before Laravel's `HandleCors` for dynamic
   origins. Preserve any product API key origin enforcement.
4. Keep the product's error status and `error` codes. Extend API route JSON
   rendering and register `ExceptionErrorCodeAugmenter` where the fleet envelope
   is the contract. Preserve any product code resolver that maps additional exceptions.
5. Add `HandleIdempotencyMiddleware` to selected write routes after auth,
   permission, throttle and cost checks. Bind `CredentialBucketResolverContract` to
   product-owned identity and tenant scope. Set trusted UUIDs through
   `HandleIdempotencyMiddleware::CREDENTIAL_PUBLIC_ID_ATTRIBUTE` and
   `HandleIdempotencyMiddleware::ORGANISATION_ID_ATTRIBUTE` for database claims.
   Keep secret-issuing routes `replayable=false`. Use a shared lock-capable cache
   and choose a record TTL greater than the lock TTL. Bound handler runtime below
   the lock TTL.
6. Set `HTTP_BASICS_IDEMPOTENCY_STORE=database` for subject-specific or
   organisation-scoped erasure. Publish with `php artisan vendor:publish --tag=http-basics-migrations`,
   apply the migration, and run the scheduler with a shared cache.
   Register `HttpBasicsEraser` in the product's resumable
   erasure orchestrator after access revocation and in-flight request drainage.
   Pass the product's user ID, public ID and credential UUIDs, and the organisation
   UUID for scoped erasure. Add the C17 conformance case and document retained
   fields and TTL in the product privacy inventory. Cache-only claims expire
   through TTL and support global retention reporting.
7. Run product fixtures for CSP and assets, CORS preflight and sequential origin
   isolation, error status and locale, and idempotency concurrency, replay and
   secret responses. Where adopting uploads, exercise the product's accepted
   types, archive policy and WebP MIME and signature checks. Record green CI
   and a week of real use in Excubia and the second product.

### Product entry points

- **Excubia.** Replace the product's `SecurityHeadersMiddleware` and
  `SetLocaleMiddleware` registrations in `bootstrap/app.php`. Transfer
  `EXCUBIA_HSTS_MAX_AGE` to `HTTP_BASICS_HSTS_MAX_AGE_SECONDS`. CSP has no `off`
  mode: roll a stronger policy out with `security.csp.mode` set to `report-only`
  in the published config, and verify the branding route's own CSP, the Vite
  assets and the inline appearance script before returning it to `enforce`.
- **Instituta.** Replace the product's `SetSecurityHeadersMiddleware` and
  `SetLocaleMiddleware` registrations in `bootstrap/app.php`. Preserve the
  `AddContractErrorCodeMiddleware` contract for the public API and verify
  JSON rendering for the MCP doors the product enables.

## Upgrading from an untagged build

These changes apply to products that tested an untagged build before the first beta.

### Configuration

Publish the configuration if the product does not have a copy:

```bash
php artisan vendor:publish --tag=http-basics-config
```

For an existing published copy, merge the changes below while preserving the
product's configuration values.

Notable configuration changes and requirements:

- **Request ID (`http-basics.request_id`):** Use `\A` and `\z` around custom
  acceptance patterns. `hidden_context_keys` lists aliases for existing readers of
  the request ID in hidden Context.

- **CORS (`http-basics.cors` / `config/cors.php`):**
  - The `http-basics.cors.validate_on_boot` switch (`HTTP_BASICS_CORS_VALIDATE_ON_BOOT`)
    has been removed. Boot-time validation of `config('cors')` now always runs.
  - When `cors.supports_credentials` is `true`, boot-time validation strictly
    forbids wildcard origins (`*`), wildcard origin patterns (`allowed_origins_patterns`),
    and wildcards in `allowed_headers` or `exposed_headers` (e.g. `allowed_headers: ['*']`).
    Every allowed origin and header must be listed explicitly, or resolved dynamically
    via a bound `AllowedOriginsResolverContract`.
  - Expose fleet headers in `config/cors.php` by merging `CorsHeaderCatalog::exposedHeaders()`
    and `CorsHeaderCatalog::allowedRequestHeaders()`.

- **Errors (`http-basics.errors`):**
  - `errors.format` controls the error envelope: `'fleet'` (default, top-level
    `message` and `error` codes) or `'problem_details'` (RFC 9457 `application/problem+json`).
  - `errors.problem_type_base_uri` optionally prefixes `type` URIs for problem details.
    When null, `about:blank` is used.

- **Idempotency (`http-basics.idempotency`):**
  - `idempotency.store` selects the backing engine (`cache` or `database`).
  - When using the database store, `idempotency.database.connection` specifies the
    connection. If unset, it falls back to the application default connection.
  - The package schedules database pruning hourly. Set `idempotency.schedule`
    to `false` if you keep an existing application-level schedule.
  - `max_handler_seconds` limits replay eligibility after the handler returns and
    must be strictly less than `lock_ttl_seconds`. Set the product's runtime timeout
    below the lock TTL and keep the write itself idempotent.
  - On API routes, request fingerprinting now includes the negotiated response
    locale (rather than the raw `Accept-Language` header), ensuring equivalent language
    negotiations match the same idempotency claim.
  - Middleware parameter syntax enforces a strict grammar: options must be exact and
    case-sensitive (`replayable=false` or `replayable=true`); invalid or misspelled
    options throw an exception at runtime.

- **Uploads (`http-basics.uploads`):**
  - If your published config predates the WebP signature, add
    `'webp' => ['52494646']` to `uploads.magic_signatures`, retaining your other
    entries. The validator also requires the detected MIME type to be `image/webp`.
  - `uploads.contexts` defines validation contexts. Archives (`.zip`, `.docx`, etc.)
    are refused by default unless `allows_archives: true` is explicitly enabled for
    that context.
  - When `allows_archives` is enabled, strict ZIP layout verification (`ZipLayoutVerifier`)
    and streaming uncompressed byte/ratio limits are enforced.

- **Missing, null and invalid values:**
  - A key missing from a block you published before it existed takes the package
    default (the publish only merges top-level blocks, so nested keys can be absent).
  - A boolean set to `null` now takes the package default instead of `false`: for
    example, a `null` `security.enabled`, `security.baseline_on_api_routes` or
    `idempotency.require_json` is now on. An explicit `false` stays off. Any other value
    of the wrong type (a string for a number, a blank string for a header value) also
    takes the default, so a blank `HTTP_BASICS_X_FRAME_OPTIONS` still sends `DENY`.
  - A present but invalid `security.csp.mode` or `request_id.accept_from` now fails at
    boot (so a deploy step such as `php artisan config:cache` or `migrate` reports it),
    instead of failing every request that needs it.
  - With `idempotency.anonymous.enabled`, a missing `idempotency.anonymous.components`
    takes `ip, user_agent, route` instead of failing at boot; a value that is not a list
    (such as `'ip'`) still fails.
  - A missing `locale.api_routes` gives the security headers the same API routes as the
    locale classifier: `api`, `api/*`, `mcp`, `mcp/*`, so `/api` itself is an API route.

- **Idempotency fingerprint version 2:** the raw query uses form semantics (`+` is a
  space, `%2B` a plus), and the fingerprint includes the media type in lower case,
  without parameters. Version 2 first ships with both changes. For deployments that
  ran an untagged build, retained replayable records keep their original fingerprints.
  Retrying one with the updated build returns `idempotency_payload_mismatch` (422)
  while the record is live. Drain old writers before rollout, retain existing records
  through their TTL, and verify the original operation's outcome before issuing a new key.

- **Quoted idempotency keys:** the draft's quoted form (`Idempotency-Key: "…"`) is
  accepted in both key formats and stored without its quotes, so `"abc"` and `abc` are
  the same key.

- **Idempotency record lifetime:** `idempotency.ttl_seconds` must be greater than
  `idempotency.lock_ttl_seconds`, or boot fails. The defaults (86400 and 60) pass.

- **Replayed idempotent responses:** their headers keep their values but are now named
  in lower case (`content-type`, `location`). HTTP header names are case-insensitive;
  check any client or test that compares them as exact strings.

### Custom integrations

- Pass a string or `null` when constructing `IdempotencyClaim` with a lease.
- Drop the file name argument from `UploadRejectedException` factory calls. The
  error codes and HTTP statuses keep their existing values.

### Migrations

Idempotency database storage is optional. The migration is **not** auto-loaded
by default. If your application uses `HTTP_BASICS_IDEMPOTENCY_STORE=database`:

1. Publish the migration:
   ```bash
   php artisan vendor:publish --tag=http-basics-migrations
   ```
2. Run migrations:
   ```bash
   php artisan migrate
   ```

> [!IMPORTANT]
> The initial migration freezes at the first stable release. Existing installations
> from untagged builds must reconcile their published migration and table with the
> [reference schema](docs/reference-schema.md). On a disposable database, republish
> the migration and use `migrate:fresh --seed`. To retain live records, drain writers,
> back up the table, and have the product migrate it explicitly. Map any legacy
> organisation keys to their product UUIDs and leave unscoped rows null. Normalize
> existing organisation UUIDs to lowercase before converting the column; scoped
> erasure compares the canonical UUID. PostgreSQL converts `metadata` from `jsonb`
> to `json`. Preserve the claim keys, leases, response data and expiry times.
> Compare the upgraded columns against the reference schema, verify lowercase
> organisation values, and run `http-basics:check` to confirm the table is reachable
> before resuming traffic.

New claims and scoped erasure both require organisation UUIDs. Supply these from
trusted product state through `ORGANISATION_ID_ATTRIBUTE` or `IdempotencyContext`,
and pass the same UUID in the erasure call.

Pruning completed records can be performed via:
```bash
php artisan http-basics:prune-idempotency
```
or by registering Laravel's `model:prune` against `Qiick\HttpBasics\Idempotency\IdempotencyRecord`.

### Middleware Registration

The package requires specific registration order in `bootstrap/app.php`:

1. **Outer global middleware (prepend):**
   - `AssignRequestIdMiddleware` must be prepended outermost so error responses (401, 404, 503)
     and maintenance responses carry `X-Request-Id`.
   - `SetSecurityHeadersMiddleware` must be prepended so baseline security headers
     (`nosniff`, `Referrer-Policy`, `Permissions-Policy`) are present on all responses.
   - `SetLocaleMiddleware` should be prepended if early maintenance responses require
     `Content-Language`.

2. **Route groups:**
   - Append `SetLocaleMiddleware` to the `web` and `api` groups to enable session/cookie
     or `Accept-Language` negotiation.
   - `ConfigureCorsMiddleware` should be placed ahead of `HandleCors` if using dynamic
     origin resolution via `AllowedOriginsResolverContract`.

3. **Per-route middleware:**
   - Register `HandleIdempotencyMiddleware` on mutating routes (`POST`, `PATCH`) after
     authentication, throttling, and authorization.
   - For endpoints that issue one-time secrets or credentials (e.g. API keys, password resets),
     always disable replay:
     ```php
     Route::post('/api/keys', ...)->middleware(HandleIdempotencyMiddleware::class.':replayable=false');
     ```

### Error Handling

Wire error augmentation into your application's bootstrap:

```php
use Qiick\HttpBasics\Errors\ExceptionErrorCodeAugmenter;
use Qiick\HttpBasics\Errors\ApiRouteJson;

// Target API routes
$exceptions->shouldRenderJsonWhen(ApiRouteJson::whenCallback(['api', 'api/*', 'mcp', 'mcp/*']));

// Augment JSON error responses with top-level error codes
$exceptions->respond(fn ($response, $exception, $request) => app(ExceptionErrorCodeAugmenter::class)
    ->respond($response, $exception, $request));
```
