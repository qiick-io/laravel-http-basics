# Changelog

All notable changes to **laravel-http-basics** (`qiick/laravel-http-basics`) are
documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.0-rc.11] - 2027-01-01

### Security

- **Idempotency diagnostics.** Redact claims and replay payloads in native and Symfony debug dumps, JSON, compatible log formatters and package exception arguments. Refuse native PHP serialization of these DTOs and omit raw backend causes from store errors.

### Upgrade notes

- Run `composer update qiick/laravel-http-basics`, then `php artisan http-basics:check`. No configuration changes or database migrations are required.
- Custom idempotency stores that serialize claims or replay responses must persist explicit fields in protected storage and reconstruct the DTOs when reading them. See [UPGRADING.md](UPGRADING.md#100-rc11) for the JSON and serialization changes.

## [1.0.0-rc.10] - 2026-12-31

### Changed

- **Public API page.** `docs/public-api.md` names the public constants, the request attributes and the `request_id` Context key, the public properties of the data classes, and the `http-basics::errors.titles.<code>` translation group.

### Security

- **CORS camelCase keys.** The provider now refuses to boot when `config/cors.php` holds any camelCase key Fruitcake reads before its snake_case key (`allowedOrigins`, `allowedOriginsPatterns`, `allowedMethods`, `allowedHeaders`, `exposedHeaders`, `supportsCredentials`, `maxAge`). Before, only `supportsCredentials` was refused, so `allowedOrigins: ['*']` or `allowedOriginsPatterns: ['#.*#']` passed boot and reflected any origin with credentials. `ConfigureCorsMiddleware` also removes every camelCase key for the request, so the resolver's origins reach `HandleCors`.
- **Data export errors.** `HttpBasicsExporter::export()` replaces a database error with a `RuntimeException` that names only the exception class and code, so the user id and public UUIDs in the query bindings no longer reach logs.
- **Anonymous idempotency secret.** `AnonymousBucketResolver` marks the secret `#[\SensitiveParameter]` and keeps it in PHP's `SensitiveParameterValue`, so `var_dump()`, `print_r()`, `var_export()`, `dump()` and `dd()` no longer show it, and serializing the resolver throws.
- **Subject identifiers in stack traces.** `HttpBasicsExporter::export()` and `HttpBasicsEraser::erase()` mark the user id and the public and free-text identifiers `#[\SensitiveParameter]`.

### Upgrade notes

- Rename any camelCase key in `config/cors.php` to its snake_case form (`allowedOrigins` to `allowed_origins`, and so on) before you upgrade: the app no longer boots with one. The error message names the key to use.

## [1.0.0-rc.9] - 2026-12-31

### Changed

- **Project governance.** The governance and contribution guides document maintainer responsibilities and private reporting. The code of conduct includes the full Contributor Covenant 2.1.

### Security

- With debug disabled, API 404 responses use `Not Found` in fleet JSON and Problem Details for Laravel's default missing-model and missing-enum-case messages, keeping model names, IDs and enum class names out of the public response (#187).

### Upgrade notes

- From `1.0.0-rc.8`, run `composer update qiick/laravel-http-basics`. No configuration changes or migrations are required. Run `php artisan http-basics:check` before you deploy. See [UPGRADING](./UPGRADING.md#100-rc9).

- With `app.debug` off, fleet JSON `message` and Problem Details `detail` now say `Not Found` for Laravel's default missing-model and missing-enum-case 404s instead of echoing model names, IDs or enum class names. Clients that matched on the diagnostic text should match on the `not_found` code instead.

## [1.0.0-rc.8] - 2026-12-28

### Added

- **Response `Vary` header.** Product middleware can call `VaryHeaderMerger::add()` to add a field name while preserving the existing entries across all `Vary` lines. It deduplicates entries case-insensitively, trims the new field name and ignores blank input (#182).

### Fixed

- **Idempotency on the cache store.** When the in-progress record was gone after the handler had run, for example after `php artisan cache:clear` during a deploy or an eviction, the client got a 503 with `Retry-After` and its retry ran the handler again. The store now tries to write the `:sealed` marker, as it does when it cannot read the record. Once it is written, the retry answers `idempotency_not_replayable`.
- **Late seal after a takeover, both stores.** A claimant that outlived its lock could write the `:sealed` marker after another request had taken the key over and completed it, and retries then got `idempotency_not_replayable` instead of the stored response. A completed record now answers before the marker (#176).

### Upgrade notes

- No configuration changes or migrations are required. Run `php artisan http-basics:check` before deploying. See [UPGRADING](./UPGRADING.md#100-rc8).

- If either idempotency store fails to read the record for a sealed key, the request returns `503 idempotency_unavailable` with `Retry-After`. The same failure returned `409 idempotency_not_replayable` in rc.7.

## [1.0.0-rc.7] - 2026-12-28

### Security

- **Idempotency cache.** `http-basics:check` warns when idempotency uses the application default cache, because `cache:clear` and `optimize:clear` can erase its locks, seals and records. The README explains how to use a dedicated store and switch safely (#178).
- **Anonymous idempotency.** When `idempotency.anonymous.enabled` is on, boot and `http-basics:check` refuse an `idempotency.anonymous.components` list without `ip`. Without it, every anonymous client of a route shares one bucket (#178).
- **Upload hard floor.** Shell, Python, Perl, Ruby, DOS batch and JavaScript MIME types and position-independent executables are now refused in every upload context, open ones included (#177).
- **Vite CSP.** `ViteFriendlyCspPolicyBuilder` adds a development origin from the hot file only when it is a valid `http` or `https` origin with an ASCII host name or IP address and a port from 1 to 65535. Malformed origins are left out of the policy (#177).

### Upgrade notes

- No migration is needed. Run `php artisan http-basics:check` before you deploy.
- With anonymous idempotency on, add `ip` to `idempotency.anonymous.components`, or the app does not boot. This changes the bucket, so let in-flight anonymous writes finish and their keys expire first, as for a secret rotation.
- Set `HTTP_BASICS_IDEMPOTENCY_CACHE_STORE` to a dedicated store when the check warns. Drain retry keys for `ttl_seconds` before you switch.

## [1.0.0-rc.6] - 2026-12-26

### Changed

- **Config validation.** Boot and `http-basics:check` now also refuse an `api_routes` entry of spaces only and a `request_id.outbound.allowed_hosts` entry with a trailing dot, such as `example.com.`. Neither matched the routes or host it seems to name.
- **Docs.** `docs/public-api.md` now says that migrations are forward-only since the first release candidate, as the README and the migration already did. The README and `CredentialBucketResolverContract` say that the bucket must name the credential and never be the secret itself, because it is stored in clear and exported. The published config explains why `idempotency.anonymous.components` should keep `ip`.
- **Support policy.** `SECURITY.md` says how long a major version is supported. The current major version gets every fix. The previous one gets security fixes for 6 months after the next one ships, and never past the end of security support of the newest Laravel version it supports. New Laravel versions are added in minor releases.

### Fixed

- **Idempotency on the cache store.** When the cache could not read the record after the handler had run, the key stayed in progress, and a retry after the stale window ran the handler again. The store now writes the `:sealed` marker, as it does when the write fails, so the retry answers `idempotency_not_replayable`.
- **Data export.** `HttpBasicsExporter` no longer reads the replay headers and bodies that it leaves out of the result, and it reads 500 records at a time. In a local test with 100,000 records of 2 KB, the peak memory fell from 680 MB to 250 MB. The rest is the returned array, which still grows with the number of records.
- **Idempotency on the database store.** A response with a replay header that is not valid UTF-8, such as a `Location` with raw Latin-1 bytes, answered 500 after the handler had run, and a retry after the stale window ran the handler again. The store now keeps such headers as base64 (`schema_version = 2`) and replays them byte for byte.
- **Pagination `Link` header.** A nested page or cursor name such as `page[number]` no longer gives links without the page.
- **Upgrade guide.** The rc.5 notes say to set the cache driver back from `deadlock-retrying-database` to `database` before a rollback.
- **Idempotency on the database store.** When the headers of a response cannot be encoded, for example because of a header name that is not valid UTF-8, the key is now sealed, so a retry never runs the handler again.

### Upgrade notes

- No migration is needed. Earlier release candidates answer `idempotency_not_replayable` for rows with `schema_version = 2`, for example during a rolling deploy or after a rollback.
- Remove the trailing dot from hosts in `HTTP_BASICS_OUTBOUND_HOSTS`, and blank entries from `api_routes`. Otherwise the app does not boot. `php artisan http-basics:check` names the key.

## [1.0.0-rc.5] - 2026-12-24

### Added

- **`http-basics:check` warnings.** The command warns when idempotency uses the `array` driver (outside tests) or the `null` cache driver. They share no locks or records between requests, so a keyed request could run twice or answer 503 while the check reported ready. It also lists the routes where `HandleIdempotencyMiddleware` does nothing because `idempotency.methods` leaves out their method, such as PUT. The exit code does not change.
- **`deadlock-retrying-database` cache driver.** Parallel requests to throttled endpoints could answer 500 when a rate limit window expired, because Laravel's `database` cache store deadlocks on MySQL and reports a locked database on SQLite. The opt-in driver sends the refused write again. A write that keeps failing still throws, so no request passes a limit because its store is busy.

### Changed

- README and install docs describe the 1.0 release candidates and install with `qiick/laravel-http-basics:^1.0@rc` until `1.0.0`. The Packagist badge includes prereleases.
- `conventions.adopted` drops F38 until `SECURITY.md` records the 2028-03-17 support date at the 1.0.0 tag. F43 stays unlisted until the full Contributor Covenant text and the OpenSSF Best Practices badge are done.
- **Config validation.** Boot and `http-basics:check` now refuse values that used to do nothing or switch a protection off without a hint: `security.x_frame_options` other than `DENY` or `SAMEORIGIN`, `api_routes` that is not a non-empty list of strings, negative limits in `uploads.contexts`, and `request_id.outbound.allowed_hosts` entries that can never match, such as `*.example.com` or `http://api.example.com`.
- **Erasure.** `HttpBasicsEraser` commits every 250 records instead of locking all records of a subject in one transaction. A run that fails or times out keeps the finished batches, and the next call continues with the rest. It also reads the cache in groups instead of once per record. In a local PostgreSQL test with 100,000 records, the longest transaction took 0.2 seconds.
- **Contributing:** a pull request now records its changes in its own file in `changelog.d/` instead of `CHANGELOG.md`. The release pull request folds the files into the new version section. CI fails when a pull request adds lines under `[Unreleased]`.

### Fixed

- **Idempotency on PostgreSQL.** A stored text response with a NUL byte was cut at that byte, so a retry got a shorter body without an error. The database store now writes such a body as base64 (`body_encoding = 'base64'`) on every engine. No migration is needed. Earlier release candidates answer `idempotency_not_replayable` for these rows.
- **Idempotency fingerprint.** Reordering JSON object keys or query parameters that PHP compares as equal numbers, such as `10` and `1e1`, no longer answers `422 idempotency_payload_mismatch` on a retry.
- **README.** The `shouldRenderJsonWhen` recipe now includes `api`, so `GET /api` no longer answers an HTML 404. The README also says that 4xx responses are replayed, that `php artisan down --render` pages carry no package headers, that the idempotency middleware ignores methods outside `idempotency.methods`, and that a published migration does not run twice.

### Security

- **Request ID.** Trusted proxy entries too wide to name a proxy no longer bypass `request_id.trust_wildcard_proxies`: `REMOTE_ADDR`, and ranges shorter than `/8` for IPv4 or `/16` for IPv6, such as `0.0.0.0/0` or `0.0.0.0/1` with `128.0.0.0/1`. They match every client, or can together, so a client could choose its own `X-Request-Id`. Other proxies in the same list stay trusted, and so do local IPv6 ranges (`fc00::/7`, `fe80::/10`).

### Upgrade notes

- If the app trusts proxies with `REMOTE_ADDR` or such a range and must keep the inbound `X-Request-Id`, set `http-basics.request_id.trust_wildcard_proxies` to `true`, or list the real proxy addresses.
- The fingerprint changes for JSON objects and query strings with numeric names, such as `{"9": 1, "10": 2}`. A retry of such a request that was first sent before the upgrade answers `422 idempotency_payload_mismatch` until its record expires (24 hours by default). It is never run twice.
- Run `php artisan http-basics:check` before deploying. It names each value to correct. For `HTTP_BASICS_OUTBOUND_HOSTS`, list each host by name.
- After a failed erasure, some records of the subject may already be erased. Call `erase()` again until it returns. The report and `SubjectErasedEvent` of the last run count only the records that were left.
- If the app copied the `shouldRenderJsonWhen` recipe, add `'api'` to its list.
- Apps that cache in their database: set the driver of that store in `config/cache.php` to `deadlock-retrying-database`. No migration is required.

## [1.0.0-rc.4] - 2026-12-22

### Fixed

- Read data-subject exports from the writer so replica lag cannot omit recent records.
- Preserve Symfony JSON exception payloads in fleet and Problem Details responses.
- Combine repeated `Accept-Language` field lines and respect `q=0` exclusions
  in explicit and wildcard matching. A wildcard prefers an eligible default locale.
- Keep the correct rate-limit policy name when middleware is reused after an
  unlimited named limiter or a named limiter that returns a response.
- Accept existing underscore hosts in deprecation documentation links. Reject
  malformed links, including port zero and incomplete percent escapes.
- Preserve zero-padded decimal config values when upgrading from earlier release candidates.

### Upgrade notes

- From `1.0.0-rc.3`: no schema change. Review locale matching, rate-limit
  policy names, deprecation documentation links and zero-padded decimal
  config values. See [UPGRADING](./UPGRADING.md#100-rc4).

## [1.0.0-rc.3] - 2026-12-21

### Fixed

- Boolean config keys no longer treat the string `'false'` as true. A present
  non-boolean value stops boot and `http-basics:check`. `(bool) 'false'` had
  enabled `request_id.trust_wildcard_proxies` and CORS credentials.
- `cors.supports_credentials` must be a real boolean at boot; the CORS
  middleware treats only `true` as credentialed.
- Outbound request-id allowlists match IPv6 hosts from Guzzle (`[::1]`) and
  bracketed `host:port` entries.
- Pagination `Link` headers accept a bracketed IPv6 trusted origin.
- Security header values and CSP `report-uri` refuse control characters; a
  `report-uri` cannot append a second CSP directive with `;` or a second
  policy with `,`. `SecurityHeaderBuilder` refuses the same values when it
  is called directly.
- `locale.max_header_bytes` and `locale.max_languages` must be greater than 0.
- `idempotency.replay_header` must be an HTTP header name. Boot refuses a
  value with a space or any other character that is not valid in a header
  name. A blank or null value still turns the header off.
- Integer config keys refuse a non-integer numeric string such as `12.9` or
  `1e2` instead of truncating it. A present string or integer of the wrong
  type stops boot instead of falling back to the default. Optional string
  keys such as `security.csp.policy` and `idempotency.replay_header` refuse
  a present value that is not a string or null.
- Integer environment values are no longer cast with `(int)` in
  `config/http-basics.php`. Laravel leaves `env()` as a string, so `45`
  stays valid and `12.9` or `1e2` reach boot unchanged. After
  `config:cache`, boot reads the cached file, not the live environment.
- `errors.problem_type_base_uri` and `idempotency.documentation_url` accept
  only an absolute `https` URI, or an `http` URI when `APP_ENV` is `local`.
  The URI must also pass `FILTER_VALIDATE_URL`, use a port from 1 to 65535,
  and use only complete percent escapes.
- Outbound request-id allowlists match canonical IPv6 spellings and ignore a
  bracketed DNS name such as `[api.example]`. A request host keeps brackets
  unless the value inside them is an IPv6 literal.
- CORS middleware writes `cors.supports_credentials` as a real boolean before
  HandleCors runs, so Fruitcake cannot coerce the string `false` to true.
  Boot refuses `cors.supportsCredentials`, which Fruitcake would otherwise
  prefer over the validated snake_case key.

### Upgrade notes

- Set every boolean `http-basics.*` key and `cors.supports_credentials` to a
  real `true` or `false`, not the strings `'true'` / `'false'` or `0` / `1`.
  Remove `cors.supportsCredentials` if it is set. If `config/http-basics.php`
  was published earlier, remove its legacy `(int)` and `(bool)` casts and
  rebuild the config cache.
- Integer keys must be integers or decimal integer strings. String keys and
  optional string keys must be strings, or null when the key is optional.
  `javascript:` documentation and problem-type URIs now fail boot.
- `idempotency.replay_header` must be a valid HTTP header name, or blank to
  disable it.
- Locale caps must stay positive. See [UPGRADING](./UPGRADING.md#100-rc3).

## [1.0.0-rc.2] - 2026-12-17

### Added

- Root `llms.txt` and a README "what / who / not for" section so agents, GitHub and Packagist share one description.
- `http-basics:check` warns when keyed requests have neither a credential bucket
  resolver nor anonymous buckets. This warning leaves the exit status unchanged.
- Release provenance: a published release now gets its CycloneDX SBOM and a source
  archive with signed build provenance (`gh attestation verify`).
- CI runs `reuse lint`, and `REUSE.toml` lets a file's own SPDX header win over
  the repository default.
- `docs/public-api.md` lists the names kept as exceptions to the fleet naming
  rules. An architecture test fails when a new class has neither a role suffix
  nor a recorded exception.

### Changed

- **Breaking for export consumers:** `HttpBasicsExporter` returns the `metadata`
  cell as one compact JSON string (or `null`) instead of a nested object, so every
  exported cell is a scalar or `null` as the fleet export contract requires.
  Decode that member to read its keys.
- `SECURITY.md` states the supported lines, that the `1.x` support end date is set
  at the 1.0.0 release, and that every published advisory carries a CVE ID.
- Pull request titles may use the `security` commit type.

### Upgrade notes

- **From `1.0.0-rc.1`: the `HttpBasicsExporter` `metadata` cell is a JSON string.** It is one compact JSON string or `null`, no longer a nested object, so every cell is a scalar or `null`. Decode it to read its keys, and update any consumer of the personal-data export. See [UPGRADING](./UPGRADING.md#100-rc2).
- The create migration changed before the first release candidate. Drain idempotent
  writes for the configured retention window, recreate the beta
  `idempotency_records` table on its configured connection, and run
  `php artisan http-basics:check`. Deploy all instances together. Follow the
  [beta table reset instructions](./UPGRADING.md#upgrading-from-a-beta).
- Update imports, upload digest fields and the shared `api_routes` setting as
  listed in [the contract upgrade notes](./UPGRADING.md#pre-rc-contract-changes).

- Customise security headers only in published `config/http-basics.php` or in
  application code. Replace older published `env()` calls with literal settings
  and remove the former variables. See the [config upgrade steps](./UPGRADING.md#security-headers-are-configured-in-code).

### Deprecated

- The `X-RateLimit-Limit`, `X-RateLimit-Remaining` and `X-RateLimit-Reset` headers
  that `ThrottleRequestsWithRateLimitHeadersMiddleware` still sends. They are
  removed in the first minor release after 1.0.0 (they are outside the frozen wire
  formats); read `RateLimit` and `RateLimit-Policy` instead. `Retry-After` stays.

### Security

- The security headers can no longer be switched off. `HTTP_BASICS_SECURITY_ENABLED`,
  `http-basics.security.enabled` and `SecurityHeadersPolicyData::$isEnabled` are
  removed, so `SetSecurityHeadersMiddleware` always sends its headers. Products tune
  the policy values in config instead.
- The package reads no environment variables for security headers, including
  CSP, HSTS, frame options, referrer policy and permissions policy. It defaults
  to enforced CSP and API baseline headers.
- Upload policy config rejects mistyped limits and allowlists at boot, and accepts
  integer strings for limits. The Eloquent idempotency record guards its fields
  against mass assignment. Request ID proxy detection refuses trust if the
  expected Laravel middleware properties are unavailable.
- Database idempotency refuses live rows using unknown schema versions or body
  encodings. An indexed generated format guard keeps new claims from scanning
  the bucket. Stored digests carry their tags without redundant algorithm columns.
- Only the configured user model can supply the user identifier used for export
  and erasure. Claims, locks and replay include the trusted organisation UUID.
- Successful responses that cannot be replayed and successful responses from
  `replayable=false` routes seal their keys without saving the response payload.
- Configured HSTS also applies to HTTPS API responses with baseline headers enabled.

- Idempotency `key_hash` and request fingerprints name their version and algorithm
  (`v2:sha256:<hex>`) in `varchar(255)` columns (as is `bucket`), so a later digest
  needs no migration. A row or fingerprint in a form this release cannot read fails
  closed: a live unreadable row blocks new claims in its bucket until it expires, and
  an unknown fingerprint tag is never replayed nor taken over, also while in progress.
  Erasure keeps a non-personal tombstone, an HMAC keyed with `APP_KEY`, until expiry,
  so an erased key is refused instead of run again. A takeover is conditional on the
  row it read, so it never revives a tombstone or a newer claim, and an unreadable
  fingerprint passed in is never written. The cache namespace, the oversized-bucket form and the
  anonymous HMAC bucket are pinned (`docs/stored-formats.md`). Deploy every instance
  at once; no rollback across this release.

### Fixed

- Preserve the idempotency migration basename across publication, including
  forced republishing.
- Include form fields and uploads in non-JSON replay identity, recognise
  idempotency methods regardless of configuration case, and return HTTP 414 for
  keyed paths that exceed the database column.
- Match Accept-Language case-insensitively, emit hyphenated language tags and
  translate idempotency refusals using the negotiated locale.

### Changed

- Require PHP 8.4 or later.
- Freeze the 1.0 export shape with ISO 8601 UTC timestamps and JSON objects for
  metadata. Move request ID trust, error response format and idempotency
  behaviour switches to published config.

- Naming, before 1.0 (no behaviour change). Every interface now uses the
  `Contract` suffix: `CredentialBucketResolver`,
  `DefaultLocaleResolver`, `ErrorRenderer`, `IdGenerator`,
  `IdempotencyStore`, `SupportedLocales`, `TrustedProxyDetector`,
  `AllowedOriginsResolver`, `ErrorCodeResolver`, `ExceptionRespondBinder`,
  `ProblemInstanceResolver`, `CspNonceProvider`, `CspPolicyBuilder`,
  `MalwareScanner`, `UploadPolicy` and `UploadPolicyResolver` gain
  `Contract`. Every enum uses the `Enum` suffix: `ClaimOutcome`, `CspMode`,
  `ErrorCode`, `IdempotencyKeyFormat`, `LocaleSource`, `MismatchMode`,
  `RequestIdAcceptFrom`, `RequestIdSource` and `ScanResult`.
- Plain names: `ErrorCodeAugmentor` → `ErrorCodeAugmenter`,
  `MachineDoorClassifier` → `ApiRouteClassifier`, `MachineDoorJson` →
  `ApiRouteJson`, and `FleetErrorRenderer` → `JsonErrorRenderer`. "Machine
  door" is now called an API route in code and docs. The public method
  `MachineDoorClassifier::isMachineDoor()` → `ApiRouteClassifier::isApiRoute()`,
  and named classifier arguments `$doors` / `$machineDoors` → `$apiRoutes` on
  `LocaleNegotiator`, `HandleIdempotencyMiddleware` and
  `ExceptionErrorCodeAugmenter`. See [UPGRADING.md](./UPGRADING.md).
- `SecurityHeadersPolicy` properties: `$enabled` → `$isEnabled`,
  `$cspNonce` → `$shouldIssueCspNonce`, `$hstsIncludeSubdomains` →
  `$shouldIncludeHstsSubdomains`, `$hstsPreload` → `$shouldPreloadHsts`,
  `$baselineOnMachineDoors` → `$shouldApplyBaselineOnApiRoutes`,
  `$hstsMaxAge` → `$hstsMaxAgeSeconds`, and `$machineDoorPatterns` →
  `$apiRoutePatterns`. Middleware booleans now read as intent:
  `HandleIdempotencyMiddleware` constructor arguments `$anonymousEnabled` →
  `$isAnonymousEnabled` and `$requireJson` → `$shouldRequireJson`, and
  `ConfigTrustedProxyDetector` `$trustWildcardProxies` →
  `$shouldTrustWildcardProxies`. Private helper arguments also use
  `should…`, including `$shouldSupportCredentials` and `$shouldCallerWin`.
- Config keys: `locale.machine_doors` → `locale.api_routes`,
  `security.baseline_on_machine_doors` → `security.baseline_on_api_routes`,
  and `security.hsts.max_age` → `security.hsts.max_age_seconds`. Environment variables: `HTTP_BASICS_BASELINE_ON_API` →
  `HTTP_BASICS_BASELINE_ON_API_ROUTES`, `HTTP_BASICS_HSTS_MAX_AGE` →
  `HTTP_BASICS_HSTS_MAX_AGE_SECONDS`, `HTTP_BASICS_IDEMPOTENCY_TTL` →
  `HTTP_BASICS_IDEMPOTENCY_TTL_SECONDS`, `HTTP_BASICS_IDEMPOTENCY_LOCK_TTL` →
  `HTTP_BASICS_IDEMPOTENCY_LOCK_TTL_SECONDS`,
  `HTTP_BASICS_IDEMPOTENCY_MAX_HANDLER` →
  `HTTP_BASICS_IDEMPOTENCY_MAX_HANDLER_SECONDS`, and
  `HTTP_BASICS_IDEMPOTENCY_STALE_AFTER` →
  `HTTP_BASICS_IDEMPOTENCY_STALE_AFTER_SECONDS`. The previous names are no
  longer read. See [UPGRADING.md](./UPGRADING.md).
- `http-basics.idempotency.database.table` and `HTTP_BASICS_IDEMPOTENCY_TABLE`
  are removed; the fixed table is `idempotency_records`.
- Removed the beta aliases: every renamed class, interface and enum name,
  `ApiRouteClassifier::isMachineDoor()` and
  `IdempotencyRejection::idempotencyErrorCode()`. Container bindings under a
  previous name are no longer used.
- Froze the idempotency schema in the `create_` migration: every date column is
  `dateTime` with no database default, `created_at` and `updated_at` are NOT NULL,
  `organisation_id` is indexed, `request_id` remains `string(128)`, and
  MySQL/MariaDB keep NO PAD binary collations. Products that published the old
  migration must recreate the table before 1.0; see [UPGRADING.md](./UPGRADING.md).
- The fleet migration switch is now `http-basics.migrations.load`
  (`HTTP_BASICS_MIGRATIONS_LOAD`). Unset, the package migration loads during
  `migrate` only for the database idempotency store (F3); `true` or `false`
  overrides that, and a product that publishes it must turn loading off.
- Readability: the service provider's `register()` is split per feature, the
  long idempotency, upload and erasure methods are split into named
  helpers, and ZIP record sizes are named constants. `pint.json` now enforces a
  blank line before control-flow statements.

### Added

- `Qiick\HttpBasics\Http\SetDeprecationHeadersMiddleware` marks a route as
  deprecated with `Deprecation` (RFC 9745), an optional `Sunset` (RFC 8594) and an
  optional `Link rel="deprecation"`.
- `Qiick\HttpBasics\Http\PaginationLinkHeaderBuilder` builds an RFC 8288 `Link`
  header (`first`, `prev`, `next`, `last`) from a Laravel paginator, on the trusted
  origin the product passes and with only the query parameters it allows.
- `Qiick\HttpBasics\Http\ThrottleRequestsWithRateLimitHeadersMiddleware` adds the
  IETF `RateLimit-Policy` and `RateLimit` fields
  (draft-ietf-httpapi-ratelimit-headers-12) to Laravel's `throttle` middleware.
- `CorsHeaderCatalog::exposedHeaders()` exposes `RateLimit` and `RateLimit-Policy`.

- F37: `Qiick\HttpBasics\Export\HttpBasicsExporter` exports the same stores as the
  eraser, read-only and JSON-encodable, for Art. 15 / 20 answers. Owned claims are
  full rows; a claim matched only by the person's credential is a reference, so
  another subject's values are never disclosed. Internal digests are omitted.
  The exact JSON shape is documented in `docs/public-api.md`.

## [1.0.0-beta.2] - 2026-11-29

### Upgrade notes

- Run `composer require qiick/laravel-http-basics:1.0.0-beta.2`. Nothing changes for a
  product that keeps the default `vite` CSP profile: no schema, config or env change is
  required.
- To adopt the strict CSP profile, add `security.csp.profile` to the published
  `config/http-basics.php` first (Laravel merges package config one level deep), then
  follow [UPGRADING.md](./UPGRADING.md), which rolls it out in report-only mode before
  enforcing it.

### Added

- Security: `security.csp.profile` (`HTTP_BASICS_CSP_PROFILE`), `vite` by default. `strict`
  builds the ASVS 5.0 Level 2 policy through `StrictCspPolicyBuilder`: a `script-src` of
  only the request nonce, `'strict-dynamic'` and the configured hashes, and `base-uri 'none'`.
  Under strict, boot refuses `security.csp.policy` / `report_only_policy`, and a CSP header
  already on the response is replaced unless the request sets
  `SecurityHeaderBuilder::KEEP_RESPONSE_CSP_ATTRIBUTE`. The `vite` profile is unchanged.
  ([#84](https://github.com/qiick-io/laravel-http-basics/pull/84))

### Fixed

- PHPStan at `max` passes with symfony/http-foundation 8.2, whose header and query bags
  type their keys as `array-key`. ([#84](https://github.com/qiick-io/laravel-http-basics/pull/84))

### Security

- CI: the fleet security check, CodeQL and OpenSSF Scorecard run on every PR, on pushes
  and weekly, and a published release gets an SBOM ([#79](https://github.com/qiick-io/laravel-http-basics/pull/79)), and
  `actions/checkout` is pinned to 7.0.1 ([#23](https://github.com/qiick-io/laravel-http-basics/pull/23)).

## [1.0.0-beta.1] - 2026-11-27

### Upgrade notes

- After the tag appears on Packagist, run
  `composer require qiick/laravel-http-basics:1.0.0-beta.1` and follow
  [UPGRADING.md](./UPGRADING.md) for product middleware, configuration and deploy checks.
- The idempotency schema is provisional until the first stable tag. For an
  existing beta migration on a disposable database, republish it with
  `php artisan vendor:publish --tag=http-basics-migrations --force` before
  refreshing the database. To retain data from an untagged build, reconcile the
  published migration and table with the [reference schema](./docs/reference-schema.md)
  and retain live idempotency records through their TTL.

### Removed

- CORS: the `http-basics.cors.validate_on_boot` switch (`HTTP_BASICS_CORS_VALIDATE_ON_BOOT`).
  Boot validation of `config('cors')` now always runs.

### Changed

- `IdempotencyClaim::$lease` is a nullable string. The upload rejection factories
  now take no file name argument.

- Boot requires a valid `request_id.accept_pattern` with absolute anchors. Request
  ID acceptance requires a whole-header match.

- Idempotency: the package now schedules database pruning hourly. Products that
  keep their own schedule can set `http-basics.idempotency.schedule` to `false`.
  Set `HTTP_BASICS_IDEMPOTENCY_TTL` and `HTTP_BASICS_IDEMPOTENCY_LOCK_TTL` to at most
  86400 seconds before upgrading. Higher values fail boot.

- The initial database migration uses portable JSON metadata and nullable UUID
  organisation scopes. Claim and erasure inputs normalize organisation UUIDs to
  lowercase.

- Idempotency: replayed response headers keep their values but are named in lower case
  (they come from `HeaderBag::all()`); HTTP header names are case-insensitive.

- Config: a boolean `http-basics.*` value set to `null` now takes the package's shipped
  default for that key instead of being read as `false`. Any other value of the wrong
  type also falls back to the shipped default, through the internal `PackageConfig`.
  The shipped defaults are constants in the package, never the environment read again,
  so a blank or `null` `HTTP_BASICS_X_FRAME_OPTIONS`, `HTTP_BASICS_REFERRER_POLICY` or
  `HTTP_BASICS_PERMISSIONS_POLICY` still sends the safe header.

- Config: a present but invalid `http-basics.security.csp.mode` or
  `http-basics.request_id.accept_from` now fails at boot, like the other enums, instead
  of on the first request that needs it. A missing key still takes its default.

- Config: with anonymous idempotency enabled, a missing
  `http-basics.idempotency.anonymous.components` now takes the shipped
  `ip, user_agent, route` instead of failing at boot; a value that is not a list still
  fails. A missing `http-basics.locale.machine_doors` now gives the security headers the
  same doors as the locale classifier (`api`, `api/*`, `mcp`, `mcp/*`), so `/api` itself
  counts as a machine door.

- Idempotency: cache-store records carry a payload version `v` (1), as the database row
  carries `schema_version`. A record without `v` reads as version 1; a record of any other
  version answers `idempotency_not_replayable`, so a rollback never replays or re-runs a
  format it cannot read (standards review S10).

- Idempotency (breaking for custom stores): `IdempotencyStore::claim()` takes an
  `IdempotencyContext` (key format, fingerprint version, request id, trace id,
  credential public id, metadata), filled by the middleware. The idempotency migration
  gains `public_id`, `bucket_version`, `credential_public_id`, `key_hash_algorithm`,
  `key_format`, `fingerprint_algorithm`, `fingerprint_version`, `body_encoding`,
  `request_id`, `trace_id`, `metadata`, `schema_version` and `completed_at` (standards
  review M4/M5). Pre-1.0 the create migration is edited in place: re-run it on a fresh
  database. A takeover of an expired or stale row gets a new `public_id` and the new
  operation's method, path and start time; `bucket` uses a binary NO PAD collation on MySQL and
  MariaDB, so it compares byte for byte (trailing spaces and letter case included),
  and a bucket over 128 characters is stored as its SHA-256.

- Idempotency: on machine doors the fingerprint includes the locale the response is
  served in, not the raw `Accept-Language` header, so `it-CH,it;q=0.9` and `it` replay the
  same response, and so do an unsupported `fr`, no header and `en` when `en` is the
  default, instead of failing with `idempotency_payload_mismatch`.

### Fixed

- Idempotency boot validation now requires the record TTL to exceed the lock TTL so
  pruning preserves claims while their lock is active.

- Idempotency: the quoted RFC 9651 form the draft sends
  (`Idempotency-Key: "8e03…"`, draft-ietf-httpapi-idempotency-key-header-09) is accepted
  in both key formats, unquoted and unescaped; `"abc"` and `abc` are the same key, and a
  `uuid` key must still be a UUID once unquoted. `IdempotencyKeyValidator` gains
  `canonicalKey()`.

- Idempotency fingerprint version 2 reads the query with form semantics and includes
  the normalized media type. Retained replayable records from untagged builds fail
  closed with `idempotency_payload_mismatch` (422) until they expire.

- Uploads: the shipped magic floor checks a `webp` upload for its `RIFF` signature, so a
  file named `.webp` with other bytes is refused (`upload_content_mismatch`).

- Idempotency: `require_json` accepts `application/<name>+json` only with a non-empty RFC
  6838 name before `+json` (`application/+json` is now 415), and the English and Italian
  415 messages name both accepted media types.

- Idempotency: a lock backend failure (Redis down mid-request) is a 503 store failure in
  both stores, a lock that cannot be released no longer turns a finished claim into an
  error, a failing `abandon()` never replaces the handler's response, and the `:sealed`
  marker is checked again once the lock is held.

- Idempotency: every cache failure in `CacheIdempotencyStore` now surfaces as
  `idempotency_unavailable` (503 with `Retry-After`) instead of a raw exception, an
  in-progress marker the cache did not store refuses the claim instead of letting the
  handler run unprotected, and `abandon()` is best effort like the database store.

- Idempotency: middleware options follow a strict grammar. Each option is trimmed (Laravel
  keeps the space in `:required, replayable=false`), keys are exact and case-sensitive,
  `replayable=` takes only `true` or `false` (any letter case), and an unknown, misspelled
  or repeated option throws. Before, `replayable=0`, `Replayable=false` or `replayble=false`
  left the route replayable and replayed the first response of a secret-issuing route.

- Idempotency: when the response and then its seal both fail to persist, the key is
  sealed through a separate `:sealed` cache entry, so a retry after
  `stale_after_seconds` answers `idempotency_not_replayable` instead of running the
  handler again; the cache store no longer reports a seal it could not write.

- CORS: with `supports_credentials`, boot now rejects `allowed_headers: ['*']`, which
  Fruitcake answers by echoing every requested header (`Authorization` included).

- Idempotency: the database store, `IdempotencyRecord::prunable()` and
  `http-basics:prune-idempotency` now read the UTC `expires_at` / `updated_at` columns
  as UTC. Under a non-UTC `app.timezone` (Europe/Rome) completed keys expired, and were
  pruned, up to the UTC offset early, so a retry inside the TTL re-ran the handler.

- Idempotency: `IdempotencyRecord` (`model:prune`) and `http-basics:prune-idempotency`
  now use `http-basics.idempotency.database.connection`, the connection the store writes
  to, instead of always the default connection.

- Idempotency: no `@pest-mutate-ignore` is left in `src/Idempotency`; every class in
  `scripts/mutate-per-class.sh` reaches its real per-class score of at least 95%.

- Idempotency: an exception thrown by the route handler, `IdempotencyStoreException`
  included, now always abandons the claim, so a retry can run it; before, a
  handler-thrown `IdempotencyStoreException` left the key locked until `lock_ttl_seconds`.

- Idempotency: a completed record whose `status_code` cannot be read is answered
  `idempotency_not_replayable` instead of being replayed as a guessed `200`, in the
  database, cache and in-memory stores alike.

- Idempotency: when the handler throws and abandoning the claim fails too (cache down),
  the handler's exception is the one rethrown.

- Idempotency: `IdempotencyRecord::on()` / `setConnection()` win over the configured
  idempotency connection.

### Security

- CORS: `ConfigureCorsMiddleware` restores both origin lists after each request.
  Workers that share configuration across requests start each request with the
  configured defaults.

### Added

- Security headers: strict CSP with a per-request nonce (`HTTP_BASICS_CSP_NONCE`). The
  built `script-src` becomes `'self' 'nonce-…' 'strict-dynamic'` (no `'unsafe-eval'`),
  `SetSecurityHeadersMiddleware` hands the nonce to `Vite::useCspNonce()` before the
  handler runs, and `security.csp.script_hashes` adds hashes of allowed inline scripts,
  validated at boot (a list of hashes, only with the nonce on). New `CspNonceProvider` contract and `RequestCspNonceProvider`
  (128 random bits per request). Standards review S2.

- Uploads: `UploadValidator`, the `SafeUpload` rule, `HardFloor`, `FileNameSanitizer`,
  per-context `UploadPolicy` from `http-basics.uploads.contexts`, and the `MalwareScanner`
  seam. Archives are refused unless a context sets `allows_archives`; an allowed ZIP is
  inflated in streaming against its budget, and `ZipLayoutVerifier` requires every local
  header at its central-directory offset with no byte unaccounted for, data descriptors
  that match the directory, and a single end record; stored entries with a data
  descriptor and symbolic link entries are refused. The package checks structure only:
  products must never extract uploads with streaming readers (see the README).

- Errors: optional RFC 9457 problem details (`http-basics.errors.format=problem_details`).
  `ProblemDetailsErrorRenderer` and a container-bound `ExceptionErrorCodeAugmenter` render
  every machine-door error response, HTML error pages included, as
  `application/problem+json`, keeping the fleet members as extension members; golden
  tests pin the wire shapes.

- Errors: design §3.5 fleet helpers — single `ErrorCode` backed enum (framework,
  `idempotency_*` and `upload_*` codes) with
  `docs/error-codes.md` catalogue (Pest fails on drift), `ErrorCodeResolver` /
  `FrameworkErrorCodeResolver`, `ErrorCodeAugmentor` (JSON ≥400 only, never
  overwrites `error`), `ExceptionRespondBinder`, `ExceptionErrorCodeAugmenter`,
  and `MachineDoorJson::whenCallback` (Illuminate-only; no Foundation types).
  `FrameworkErrorCodeResolver` keeps an `IdempotencyRejection`'s own code, and a
  Pest test fails when an exception the package lets escape has no documented code.
- Idempotency: `HandleIdempotencyMiddleware`, `Fingerprinter`, `CacheIdempotencyStore`,
  `DatabaseIdempotencyStore`, `AnonymousBucketResolver`, `FleetErrorRenderer`,
  `IdempotencyRejection`, contract seams (`CredentialBucketResolver`, `IdempotencyStore`,
  `ErrorRenderer`), and testing helpers (`FixedClock`, `InMemoryIdempotencyStore`,
  `FakeCredentialBucketResolver`, `assertIdempotentReplay`, `assertNoSensitiveBucketData`).
  Per-route replay of 2xx/422 (not 429/5xx/Set-Cookie/streams); server-side buckets only;
  boot validation for TTLs, key format, anon secret length, and lock/handler bounds.
- Security headers: `SecurityHeaderBuilder`, `SetSecurityHeadersMiddleware`,
  `SecurityHeadersPolicy`, `CspMode`, `CspPolicyBuilder` /
  `ViteFriendlyCspPolicyBuilder`, and `assertSecurityHeaders`. Never clobbers
  existing HSTS/XFO/Referrer/Permissions/nosniff; if either CSP or CSP-RO is
  already present, neither CSP header is added; machine doors get baseline
  only; HSTS only when `max_age>0` and the request is secure; CSP `report-uri`
  is appended to the built/override string before set; install with global
  prepend so maintenance 503 carries the headers. Vite hot origin is
  feature-detected via `devServerUrl()` (Laravel 13+; skipped on 12).
- Locale negotiation: `LocaleNegotiator`, `SetLocaleMiddleware`,
  `MachineDoorClassifier`, `SupportedLocales` / `DefaultLocaleResolver` seams,
  and testing helpers (`ArraySupportedLocales`, `FixedDefaultLocaleResolver`,
  `assertContentLanguage`, `assertVaryAcceptLanguage`). Machine doors honour
  capped Accept-Language; web ignores it; `Content-Language` on responses;
  `Vary` when Accept-Language was read; exact locale beats prefix; install on
  `web` / `api` groups (optional global prepend for maintenance 503).
- Request id: `RequestId`, `RequestIdResolver`, `AssignRequestIdMiddleware`,
  `RequestIdPropagator`, `IdGenerator` / `TrustedProxyDetector` seams, and
  testing doubles (`FixedIdGenerator`, trusted-proxy detectors,
  `assertRequestIdEchoed`). Default `accept_from=trusted_proxy`; outbound
  allowlist empty (no propagation) until configured.
- Package scaffold: auto-discovered `HttpBasicsServiceProvider`, publishable
  `config/http-basics.php` (tag `http-basics-config`), Pest + Testbench, Pint,
  PHPStan level max, qiick standards pack pinned to app-ui `v0.12.0`, CI matrix
  (PHP 8.3/8.4/8.5 × Laravel 12/13 × lowest/stable) with `composer validate
  --strict`, `composer audit`, SHA-pinned Actions, and README header banners.

### Documentation

- Dependency register `docs/dependencies.md`: one row per runtime
  `composer.json` `require` entry with constraint rationale, usage,
  maintainer, license, known risk and an in-package exit plan.

[Unreleased]: https://github.com/qiick-io/laravel-http-basics/compare/v1.0.0-rc.11...HEAD
[1.0.0-rc.11]: https://github.com/qiick-io/laravel-http-basics/compare/v1.0.0-rc.10...v1.0.0-rc.11
[1.0.0-rc.10]: https://github.com/qiick-io/laravel-http-basics/compare/v1.0.0-rc.9...v1.0.0-rc.10
[1.0.0-rc.9]: https://github.com/qiick-io/laravel-http-basics/compare/v1.0.0-rc.8...v1.0.0-rc.9
[1.0.0-rc.8]: https://github.com/qiick-io/laravel-http-basics/compare/v1.0.0-rc.7...v1.0.0-rc.8
[1.0.0-rc.7]: https://github.com/qiick-io/laravel-http-basics/compare/v1.0.0-rc.6...v1.0.0-rc.7
[1.0.0-rc.6]: https://github.com/qiick-io/laravel-http-basics/compare/v1.0.0-rc.5...v1.0.0-rc.6
[1.0.0-rc.5]: https://github.com/qiick-io/laravel-http-basics/compare/v1.0.0-rc.4...v1.0.0-rc.5
[1.0.0-rc.4]: https://github.com/qiick-io/laravel-http-basics/compare/v1.0.0-rc.3...v1.0.0-rc.4
[1.0.0-rc.3]: https://github.com/qiick-io/laravel-http-basics/compare/v1.0.0-rc.2...v1.0.0-rc.3
[1.0.0-rc.2]: https://github.com/qiick-io/laravel-http-basics/compare/v1.0.0-rc.1...v1.0.0-rc.2
[1.0.0-beta.2]: https://github.com/qiick-io/laravel-http-basics/compare/v1.0.0-beta.1...v1.0.0-beta.2
[1.0.0-beta.1]: https://github.com/qiick-io/laravel-http-basics/compare/55a3690750baca3d6468a7465d606d8fe8a4e6c0...v1.0.0-beta.1
