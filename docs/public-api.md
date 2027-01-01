# Public API

Everything listed here is the public API frozen at 1.0: it changes only as the
deprecation policy allows. Everything else in `src/` is marked `@internal` and may
change in any release. `tests/Arch/PublicApiTest.php` fails when a class is neither
`@api` nor `@internal`, or when an `@api` class is missing from this page.

## Classes, interfaces and enums

The public contract covers class names, public methods, public constants with
their values, public properties of the readonly data classes (`ErasureReport`,
`RequestIdData`, `IdempotencyContextData` and the other `*Data` classes listed
below), and enum cases with their backing values; members tagged `@internal` are
not part of the contract. Constructors used by the provider for container wiring are
internal unless this documentation explicitly supports direct construction.

### `Qiick\HttpBasics\Cache`

- `DeadlockRetryingDatabaseStore` (class)

### `Qiick\HttpBasics\Contracts`

- `AllowedOriginsResolverContract` (interface)
- `CredentialBucketResolverContract` (interface)
- `CspNonceProviderContract` (interface)
- `CspPolicyBuilderContract` (interface)
- `DefaultLocaleResolverContract` (interface)
- `ErrorCodeResolverContract` (interface)
- `ExceptionRespondBinderContract` (interface)
- `IdGeneratorContract` (interface)
- `IdempotencyErrorRendererContract` (interface)
- `IdempotencyStoreContract` (interface)
- `MalwareScannerContract` (interface)
- `ProblemInstanceResolverContract` (interface)
- `SupportedLocalesContract` (interface)
- `TrustedProxyDetectorContract` (interface)
- `UploadPolicyContract` (interface)
- `UploadPolicyResolverContract` (interface)

### `Qiick\HttpBasics\Cors`

- `ConfigureCorsMiddleware` (class)
- `CorsConfigValidator` (class)
- `CorsHeaderCatalog` (class)
- `NullAllowedOriginsResolver` (class)
- `OriginNormalizer` (class)

### `Qiick\HttpBasics\Erasure`

- `ErasureReport` (class)
- `HttpBasicsEraser` (class)
- `OrganisationScopeUnsupportedException` (class)

### `Qiick\HttpBasics\Errors`

- `ErrorCodeEnum` (enum)
- `ErrorCodeAugmenter` (class)
- `ExceptionErrorCodeAugmenter` (class)
- `FrameworkErrorCodeResolver` (class)
- `ApiRouteJson` (class)
- `JsonErrorRenderer` (class)
- `ProblemDetailsErrorRenderer` (class)

### `Qiick\HttpBasics\Events`

- `SubjectErasedEvent` (class)

### `Qiick\HttpBasics\Export`

- `HttpBasicsExporter` (class)

### `Qiick\HttpBasics\Http`

- `PaginationLinkHeaderBuilder` (class)
- `SetDeprecationHeadersMiddleware` (class)
- `ThrottleRequestsWithRateLimitHeadersMiddleware` (class)
- `VaryHeaderMerger` (class)

`VaryHeaderMerger::add(ResponseHeaderBag $headers, string $token): void` adds a
header field name such as `Accept-Language` to a response's `Vary` header.
It updates the header bag in place, combines existing `Vary` lines into one
and deduplicates tokens case-insensitively. It trims the supplied field name
and leaves the header untouched if it is blank.

### `Qiick\HttpBasics\Idempotency`

- `AnonymousBucketResolver` (class)
- `CacheIdempotencyStore` (class)
- `ClaimOutcomeEnum` (enum)
- `DatabaseIdempotencyStore` (class)
- `Fingerprinter` (class)
- `HandleIdempotencyMiddleware` (class)
- `IdempotencyClaimData` (class)
- `IdempotencyContextData` (class)
- `IdempotencyKeyFormatEnum` (enum)
- `IdempotencyKeyValidator` (class)
- `IdempotencyRecord` (class)
- `IdempotencyRejectionException` (class)
- `IdempotencyScopeData` (class)
- `IdempotencyStoreException` (class)
- `NullCredentialBucketResolver` (class)
- `PayloadTooLargeException` (class)
- `ReplayHeaderSanitizer` (class)
- `ReplayableResponseData` (class)

Claim keys and leases, and replay headers and bodies, are public readonly fields.
Native debug dumps, Symfony dumps using the provider's casters, JSON and log
formatters that honor `JsonSerializable` use the redacted projection.
`serialize()` throws for either DTO. Array casts, reflection and `var_export()`
expose the public fields, so avoid those representations in diagnostics. Custom
dump handlers with their own cloners must apply the same redaction.
Store failures omit raw backend causes, and application query and cache
listeners must omit bindings and values from idempotency storage.

### `Qiick\HttpBasics\Laravel`

- `HttpBasicsServiceProvider` (class)

### `Qiick\HttpBasics\Locale`

- `LocaleNegotiator` (class)
- `LocaleResolutionData` (class)
- `LocaleSourceEnum` (enum)
- `ApiRouteClassifier` (class)
- `SetLocaleMiddleware` (class)

### `Qiick\HttpBasics\RequestId`

- `AssignRequestIdMiddleware` (class)
- `RequestIdData` (class)
- `RequestIdAcceptFromEnum` (enum)
- `RequestIdPropagator` (class)
- `RequestIdResolver` (class)
- `RequestIdSourceEnum` (enum)

### `Qiick\HttpBasics\Security`

- `CspModeEnum` (enum)
- `RequestCspNonceProvider` (class)
- `SecurityHeaderBuilder` (class)
- `SecurityHeadersPolicyData` (class)
- `SetSecurityHeadersMiddleware` (class)
- `StrictCspPolicyBuilder` (class)
- `ViteFriendlyCspPolicyBuilder` (class)

### `Qiick\HttpBasics\Testing`

- `AlwaysTrustedProxyDetector` (class)
- `ArraySupportedLocales` (class)
- `FakeCredentialBucketResolver` (class)
- `FixedDefaultLocaleResolver` (class)
- `FixedIdGenerator` (class)
- `InMemoryIdempotencyStore` (class)
- `NeverTrustedProxyDetector` (class)

### `Qiick\HttpBasics\Uploads`

- `ArrayUploadPolicy` (class)
- `ConfigUploadPolicyResolver` (class)
- `DetectedMimeExtension` (class)
- `FileNameSanitizer` (class)
- `HardFloor` (class)
- `MismatchModeEnum` (enum)
- `NullMalwareScanner` (class)
- `SafeUploadRule` (class)
- `ScanResultEnum` (enum)
- `UploadRejectedException` (class)
- `UploadValidator` (class)
- `ValidatedUploadData` (class)

### Testing functions (`Qiick\HttpBasics\Testing`)

- `assertRequestIdEchoed()`
- `assertContentLanguage()`
- `assertVaryAcceptLanguage()`
- `assertSecurityHeaders()`
- `assertIdempotentReplay()`
- `assertNoSensitiveBucketData()`

### Public constants

| Constant | Value |
| --- | --- |
| `Cache\DeadlockRetryingDatabaseStore::DRIVER` | `deadlock-retrying-database` |
| `Erasure\HttpBasicsEraser::DELETE`, `ANONYMISE` | `delete`, `anonymise` |
| `Idempotency\AnonymousBucketResolver::BUCKET_PREFIX` | `v1:anonymous:hmac-sha256:` |
| `Idempotency\Fingerprinter::VERSION` | `2` |
| `Idempotency\HandleIdempotencyMiddleware::HEADER` | `Idempotency-Key` |
| `Idempotency\HandleIdempotencyMiddleware::DEFAULT_REPLAY_HEADER` | `Idempotent-Replayed` |
| `Idempotency\IdempotencyRecord::TABLE_NAME` | `idempotency_records` |
| `Idempotency\IdempotencyScopeData::KEY_HASH_PREFIX` | `v2:sha256:` |
| `RequestId\RequestIdData::HEADER` | `X-Request-Id` |
| `RequestId\RequestIdData::PATTERN` | the anchored request id pattern |
| `RequestId\RequestIdResolver::VISIBLE_CONTEXT_KEY` | `request_id` |

The request attribute constants are listed under
[Request attributes and Context keys](#request-attributes-and-context-keys).

### Removed beta names

The names before the 1.0 naming pass are removed before the first stable tag; the
full beta-to-1.0 table is in `UPGRADING.md`. A previous class, interface or enum
name does not resolve, `ApiRouteClassifier::isMachineDoor()` does not exist, and
a container binding under a previous name is not used. The previous config keys
and environment variables in `UPGRADING.md` are not read.

### Naming exceptions

The 1.0 naming pass gave every interface, enum, event, exception, middleware,
command and data object its role suffix. The names below do not follow the fleet
naming rules to the letter. They are kept on purpose and freeze with the rest of
this page, because a second rename would cost adopters another edit for no gain
in clarity. `tests/Arch/PackageArchitectureTest.php` fails when a new class has
neither a role suffix nor an entry in `tests/Arch/naming-architecture.php`. `tests/Arch/PublicApiTest.php`
fails when this table and the public entries of that file differ.

| Name | Why it stays |
| --- | --- |
| `ApiRouteJson` | A static factory for the `shouldRenderJsonWhen()` callback, with no role in the fleet table. It already replaced the beta name `MachineDoorJson`, and the README setup snippet for `bootstrap/app.php` uses it. |
| `ArraySupportedLocales` | Named after `SupportedLocalesContract`, which it implements. |
| `DetectedMimeExtension` | A lookup table named after the value it returns. |
| `ErasureReport`, `ErasureReport::$dryRun` | The fleet erasure contract fixes the class and the property name. |
| `Fingerprinter` | The name is its role: it fingerprints a request. |
| `HardFloor` | The domain term for the extensions no upload policy can allow. |
| `IdempotencyRecord` | An Eloquent model, which takes a bare domain noun. |
| `UploadPolicyContract::allowsSvg()`, `allowsArchives()` and the `allows_svg`, `allows_archives` context keys | They read as a yes/no question without an `is`, `has`, `can` or `should` prefix, and products already implement the interface. |
| `LocaleResolutionData::$didReadAcceptLanguage` | `did` states a past fact that `has` would blur. |
| `ReplayHeaderSanitizer::responseHasDeniedHeaders()` | The subject comes first so the call reads as a sentence. |
| Boolean config keys (`migrations.load`, `request_id.trust_wildcard_proxies`, `security.csp.nonce`, `security.hsts.include_subdomains`, `security.hsts.preload`, `security.baseline_on_api_routes`, `idempotency.require_json`, `idempotency.anonymous.enabled`) | Config keys follow Laravel's config style (`enabled`, imperative verbs), and operators already publish this file. |

The package also uses role nouns of its own next to the fleet's (`Resolver`,
`Validator`, `Renderer`, `Store`, `Normalizer` and the others listed under
`packageRoles` in `tests/Arch/naming-architecture.php`).

## Config keys

- `api_routes` (a non-empty list) shares route patterns across locale, errors, idempotency and security headers.

Every key below sits under `http-basics.` in `config/http-basics.php`; the published
file documents each one.

- `migrations.load` (default `null`: load the migration only when `idempotency.store` is `database`; `true` or `false` overrides it; set `false` after publishing the migration)
- `errors.format`
- `errors.problem_type_base_uri` (absolute `https` URI, or `http` when `APP_ENV` is `local`; complete percent escapes only; null keeps `about:blank`)
- `uploads.magic_signatures`
- `uploads.contexts`
- `request_id.hidden_context_keys`
- `request_id.accept_pattern`
- `request_id.accept_from`
- `request_id.trust_wildcard_proxies`
- `request_id.outbound.allowed_hosts` (`host`, `host:port`, or `*` for every host)
- `locale.supported`
- `locale.cookie`
- `locale.fallback`
- `locale.max_header_bytes`
- `locale.max_languages`
- `security.x_frame_options` (`DENY` or `SAMEORIGIN`)
- `security.referrer_policy`
- `security.permissions_policy`
- `security.csp.mode`
- `security.csp.nonce`
- `security.csp.policy`
- `security.csp.profile`
- `security.csp.report_only_policy`
- `security.csp.report_uri` (no control characters, `;` or `,`)
- `security.csp.script_hashes`
- `security.hsts.max_age_seconds`
- `security.hsts.include_subdomains`
- `security.hsts.preload`
- `security.baseline_on_api_routes`
- `idempotency.store`
- `idempotency.schedule`
- `idempotency.cache_store`
- `idempotency.database.connection`
- `idempotency.database.subject_model`
- `idempotency.ttl_seconds`
- `idempotency.lock_ttl_seconds`
- `idempotency.max_handler_seconds`
- `idempotency.stale_after_seconds`
- `idempotency.key_format`
- `idempotency.max_key_length`
- `idempotency.max_body_bytes`
- `idempotency.max_response_bytes`
- `idempotency.replay_header` (HTTP header name; blank or null turns it off)
- `idempotency.methods` (non-empty list of HTTP method tokens up to 16 characters, matched case-insensitively)
- `idempotency.require_json` (defaults to `true`; `false` includes non-JSON bodies in replay identity)
- `idempotency.anonymous.enabled`
- `idempotency.anonymous.secret`
- `idempotency.anonymous.components`
- `idempotency.documentation_url` (absolute `https` URI, or `http` when `APP_ENV` is `local`; complete percent escapes only; null omits the field)
- `idempotency.replay_headers`
- `idempotency.denied_replay_headers`

The package also reads `app.locale` and `app.fallback_locale`, and validates Laravel's
own `cors.*` config at boot.

`idempotency.max_handler_seconds` sets the elapsed budget for saving a replayable
response. See the [handler budget decision](decisions/2026-11-27-idempotency-handler-budget.md).

## Cache drivers

- `deadlock-retrying-database`: opt-in, for a store in `config/cache.php`. It takes the settings
  of Laravel's `database` driver and builds a `DeadlockRetryingDatabaseStore`. The number of
  attempts and the pauses between them are not part of the contract.

## Environment variables

- `APP_FALLBACK_LOCALE`
- `HTTP_BASICS_IDEMPOTENCY_ANON_SECRET`
- `HTTP_BASICS_IDEMPOTENCY_CACHE_STORE`
- `HTTP_BASICS_IDEMPOTENCY_CONNECTION`
- `HTTP_BASICS_IDEMPOTENCY_LOCK_TTL_SECONDS`
- `HTTP_BASICS_IDEMPOTENCY_MAX_BODY_BYTES`
- `HTTP_BASICS_IDEMPOTENCY_MAX_HANDLER_SECONDS`
- `HTTP_BASICS_IDEMPOTENCY_MAX_RESPONSE_BYTES`
- `HTTP_BASICS_IDEMPOTENCY_STALE_AFTER_SECONDS`
- `HTTP_BASICS_IDEMPOTENCY_STORE`
- `HTTP_BASICS_IDEMPOTENCY_TTL_SECONDS`
- `HTTP_BASICS_LOCALE_MAX_HEADER_BYTES`
- `HTTP_BASICS_LOCALE_MAX_LANGUAGES`
- `HTTP_BASICS_MIGRATIONS_LOAD`
- `HTTP_BASICS_OUTBOUND_HOSTS`
- `HTTP_BASICS_SUPPORTED_LOCALES`

## Artisan commands

- `http-basics:check` validates configuration and checks the selected idempotency stores.
- `http-basics:prune-idempotency` (`--hours`, `--dry-run`)

## Publish tags

- `http-basics-config`
- `http-basics-migrations`
- `http-basics-lang`

## Migrations

- `2026_11_22_000001_create_idempotency_records_table`: optional, for the database
  idempotency store. Loaded during `migrate` when `http-basics.migrations.load`
  (env `HTTP_BASICS_MIGRATIONS_LOAD`) is `true`, or, while it is unset, when
  `http-basics.idempotency.store` is `database`; publish with `http-basics-migrations`
  and set the switch to `false` to own it in the product instead. Schema in
  `docs/reference-schema.md`. Frozen since the first release candidate: a later
  schema change comes as a new, forward-only migration.

## Request attributes and Context keys

The product sets the first two before `HandleIdempotencyMiddleware` runs; the package
sets the others. Use the constants, not the strings.

| Constant | Name | Set by | Holds |
| --- | --- | --- | --- |
| `HandleIdempotencyMiddleware::CREDENTIAL_PUBLIC_ID_ATTRIBUTE` | `http_basics.credential_public_id` | product | the credential UUID stored on the record |
| `HandleIdempotencyMiddleware::ORGANISATION_ID_ATTRIBUTE` | `http_basics.organisation_id` | product | the organisation UUID stored on the record |
| `SecurityHeaderBuilder::KEEP_RESPONSE_CSP_ATTRIBUTE` | `http_basics.keep_response_csp` | product | `true` keeps a CSP the response already set |
| `RequestCspNonceProvider::ATTRIBUTE` | `http_basics.csp_nonce` | package | the request's CSP nonce |
| `LocaleNegotiator::ATTRIBUTE` | `http_basics.locale` | package | the `LocaleResolutionData` of the request |
| `RequestIdResolver::VISIBLE_CONTEXT_KEY` | `request_id` (Laravel `Context`) | package | the request id that logs and queued jobs carry |

## Translations

- `http-basics::idempotency.*`: one line per refusal code, shipped in `en` and `it`;
  products override them through the `http-basics-lang` publish tag.
- `http-basics::errors.titles.<code>`: the RFC 9457 `title` that
  `ProblemDetailsErrorRenderer` sends for an error code. The package ships no lines;
  a product adds them in `lang/vendor/http-basics/<locale>/errors.php` under `titles`.
  Without a line the problem response has no `title`.

## Wire formats

- `error` codes: `docs/error-codes.md` (`Qiick\HttpBasics\Errors\ErrorCodeEnum`).
- Headers: `X-Request-Id`, `Idempotency-Key`, `Idempotent-Replayed` (configurable),
  `Content-Language`, and the security headers listed in the README.
- Opt-in API headers: `Deprecation`, `Sunset` and `Link` (`rel` `deprecation`,
  `first`, `prev`, `next`, `last`), `RateLimit-Policy`, `RateLimit` and
  `Retry-After`, in the forms the README documents.
- Not frozen: the `X-RateLimit-Limit`, `X-RateLimit-Remaining` and
  `X-RateLimit-Reset` headers `ThrottleRequestsWithRateLimitHeadersMiddleware`
  inherits from Laravel. They are deprecated from their first release, as an
  announced exception to the major-only removal rule, and are removed in the
  first minor release after 1.0.0.

## Events

`Qiick\HttpBasics\Events\SubjectErasedEvent` carries an `ErasureReport` with
counts and retention reasons. The eraser dispatches it after a successful real
run and after the transaction commits when a transaction is active. Dry runs
only return the report.

## Data export (F37)

`Qiick\HttpBasics\Export\HttpBasicsExporter` resolves from the container without
arguments. The product's export orchestrator calls:

```php
public function export(
    string $userId,
    string $userPublicId,
    array $publicIds = [],
    ?string $organisationId = null,
): array;
```

The result is JSON-encodable and keyed by the same stores as
`ErasureReport::toArray()`:

```json
{
  "idempotency_records": {
    "basis": "observed",
    "rows": [
      {
        "public_id": "0199…",
        "bucket": "session:…",
        "user_id": "123456",
        "organisation_id": null,
        "credential_public_id": null,
        "key_format": "uuid",
        "method": "POST",
        "path": "/items",
        "fingerprint_version": 2,
        "status": "completed",
        "status_code": 201,
        "body_encoding": "utf-8",
        "request_id": "…",
        "trace_id": null,
        "schema_version": 1,
        "completed_at": "2026-11-30T10:00:00Z",
        "created_at": "2026-11-30T10:00:00Z",
        "updated_at": "2026-11-30T10:00:00Z",
        "expires_at": "2026-12-01T10:00:00Z",
        "metadata": "{\"upload\":{\"size\":2048}}"
      },
      {
        "type": "idempotency_record_reference",
        "public_id": "0199…",
        "method": "POST",
        "status": "completed",
        "completed_at": "2026-11-30T11:00:00Z",
        "created_at": null
      }
    ]
  },
  "cache:<name>": {"basis": "observed", "rows": []}
}
```

The 1.0 JSON contract uses ISO 8601 UTC timestamps at whole-second precision
with a `Z` suffix. Fractional seconds are truncated and absent timestamps are
`null`. Every cell is a scalar or `null`, as the fleet export contract requires.
The `metadata` member is therefore one compact JSON string (the stored object,
nested objects and arrays included) or `null`: decode it to read its keys.

The exporter reads 500 records at a time and never reads replay headers or bodies.
It still returns every row in one array, so its memory use grows with the number of
stored records of the subject: about 250 MB for 100,000 of them.

Every store is `observed`: this package stores operational metadata, not data the
person provided under consent or contract. Rows come in `id` order. Full rows are
returned when the record's `user_id` is the subject, or when it has no `user_id`
and matched a supplied `credential_public_id` (the eraser treats both as the
subject's). A credential match on a row with another `user_id` belongs to that
person: it is returned as a
`idempotency_record_reference` carrying the operation's public id, method,
status and timestamps, never the other subject's bucket, path, scope, metadata,
request ids or replay content.

The sealed cache markers are keyed by irreversible hashes and carry only a
boolean, so no subject-readable row is exported from them; TTL remains their
retention mechanism. The export never writes, dispatches events, or returns
`key_hash`, `fingerprint`, `lease`, replay headers, replay bodies, or secrets.
Internal security digests are omitted entirely, without presence markers.
Row selection mirrors the eraser (authenticated user id or supplied public UUIDs,
optionally narrowed to one organisation). Malformed public ids and an
organisation-scoped request against a cache-only store throw.

## Interface evolution

Every interface above (each `*Contract`) can be implemented by the app. A
product implements its own `CredentialBucketResolverContract`,
`AllowedOriginsResolverContract`, `ProblemInstanceResolverContract` or
`MalwareScannerContract` (a ClamAV or cloud scanner, say), and may rebind the
store, error renderer, error code resolver, id generator, locale, trusted proxy,
CSP and upload policy contracts the package ships defaults for. Adding a method,
or a parameter (even an optional one), to any of them breaks every implementer,
so it is a **breaking change** and waits for a major release. A new capability
ships as a new, optional interface that the package detects with `instanceof`;
the existing interface stays unchanged. Removing a method, widening a parameter
type the package passes or narrowing a return type the package expects is
breaking for the same reason. Before 1.0.0 such a change may land in a
pre-release and is recorded in `UPGRADING.md`.

## Deprecation policy

This package follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

- **Default security headers.** The default header values, including the built-in
  CSP, are part of the 1.x compatibility contract. Tightening them in a way that
  changes existing application behaviour requires a major release. Minor releases
  may add opt-in policies. Applications can tighten their own policy in the
  published config file or in code.
- **Deprecation in minor releases.** Mark deprecated PHP symbols with
  `@deprecated`, issue a runtime notice where appropriate, and document the
  deprecated API in `CHANGELOG.md` under **Deprecated** and its replacement
  in `UPGRADING.md`. The deprecated API keeps working for at least one minor
  release.
- **Removal in major releases.** Starting with 1.0.0, remove deprecated
  public APIs only in a major release.
- **Pre-1.0 changes.** A minor release may include breaking changes. Record
  every break in `UPGRADING.md` before tagging the release. Migrations are
  forward-only since the first release candidate.
