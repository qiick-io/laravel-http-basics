# Reference schema: idempotency records

Optional database store for `Idempotency-Key`. The package migration loads with
`php artisan migrate` by default:

```bash
php artisan migrate
```

A product that wants to own the migration publishes it and turns package loading
off, so Laravel runs only one copy:

```bash
php artisan vendor:publish --tag=http-basics-migrations
# set HTTP_BASICS_MIGRATIONS_LOAD=false in .env
php artisan migrate
```

Until `1.0.0` the create migration is edited in place. Tests load the same migration.

| Column | Type | Notes |
| --- | --- | --- |
| `id` | bigint PK | Internal only |
| `public_id` | `uuid` null, unique | UUIDv7 stamped with the claim time and exposed as the operation ID. A takeover gets a new one. Erasure clears it when anonymising a row. |
| `bucket` | `varchar(255)` null, binary NO PAD collation on MySQL (`utf8mb4_0900_bin`, MySQL 8.0+) and MariaDB (`utf8mb4_nopad_bin`) | Server-side credential or anonymous bucket, compared byte for byte on every engine. Buckets over 128 characters become `sha256:<hex>`; the column leaves room for a longer tagged digest. Null detaches an anonymised row from replay. |
| `user_id` | `varchar(255)` null, indexed | Authenticated user's key, without a user-table dependency. Uses the same comparison as `bucket`. |
| `organisation_id` | UUID null, indexed | Lowercase server-resolved scope for erasure and export. Null marks an unscoped claim. |
| `bucket_version` | `smallint`, default `1` | Versions the bucket scheme; `1` = raw product bucket, `sha256:<hex>` over 128 characters, or `anon:` + HMAC-SHA-256 (see [stored-formats.md](./stored-formats.md)) |
| `credential_public_id` | `uuid` null, indexed | Canonical lowercase principal or key UUID from `IdempotencyContext::$credentialPublicId`. |
| `key_hash` | `varchar(255)` | `v2:sha256:<hex>` of the client key; rows from beta.2 and earlier hold the bare hex and are still matched ([stored-formats.md](./stored-formats.md)) |
| `key_hash_algorithm` | `varchar(32)`, default `sha256` | |
| `key_format` | `varchar(16)` | `uuid` or `sf-string`, from the claim context |
| `method` | `varchar(16)` | HTTP method |
| `path` | `varchar(2048)` | Raw `getPathInfo()` |
| `fingerprint` | `varchar(255)` | `v2:sha256:<hex>` request fingerprint (method, path+query, normalized media type, bucket, body, served locale on API routes) |
| `fingerprint_algorithm` | `varchar(32)`, default `sha256` | |
| `fingerprint_version` | `smallint`, default `2` | `IdempotencyContext::$fingerprintVersion` (`Fingerprinter::VERSION`); version 2 uses form query semantics and includes the media type in lower case, without parameters |
| `lease` | `varchar(64)` | Opaque owner token (NOT NULL) |
| `status` | `varchar(32)`, default `in_progress` | `in_progress` / `completed` |
| `status_code` | `smallint` null | Completed replayable responses only |
| `headers_json` | `text` null | Allowlisted replay headers (`Idempotent-Replayed` is never stored) |
| `body` | `longText` null | Capped by `max_response_bytes` (request bodies use `max_body_bytes`) |
| `body_encoding` | `varchar(16)`, default `utf-8` | Leaves room for `base64` |
| `request_id` | `varchar(128)` null | `X-Request-Id` of the claiming request; null when the id does not match the request-id pattern |
| `trace_id` | `char(32)` null, indexed | W3C trace-id, lowercase hex; empty until a trace-context module fills it (indexed now so 1.0 needs no later index on a hot table) |
| `metadata` | Laravel `json()` null | Namespaced keys with plain values, up to 4 KiB. Limited to non-secret values and excludes `tracestate`. |
| `schema_version` | `smallint`, default `1` | Row format, including how `headers_json` is serialised |
| `completed_at` | `datetime` null | Set when the response is stored or the key sealed (UTC) |
| `created_at`, `updated_at` | `datetime` NOT NULL | Written as UTC by PHP; no database default |
| `expires_at` | `datetime` | Future-dated; enforced on read; index for prune |

`key_hash`, `fingerprint` and `lease` are `varchar(64)`, not the `char(64)` of the
standards review: PostgreSQL right-pads `CHAR` values shorter than the column, so
equality comparisons on them break. Every value the store writes is exactly 64
characters, so nothing else changes.

The package's cache keys stay `http-basics:v1:<bucket>:<key_hash>` and seals add
the `:sealed` suffix. `v1` is the key-format version, not a row schema version;
it stays through 1.0 so a cache written before an upgrade remains readable.

**Unique** `(bucket, key_hash)`. **Indexes** `expires_at`, `organisation_id`,
`user_id`, `credential_public_id`, `trace_id`. Every date column is `dateTime` on
all engines: MySQL `TIMESTAMP` stops working in 2038. `created_at` and `updated_at`
are NOT NULL with no database default; the store supplies UTC timestamps from PHP.

Completed rows with `body` and `status_code` both null are **unreplayable**: the
handler ran but the response could not be stored (or exceeded `max_response_bytes`).
Retries return `409 idempotency_not_replayable` and never re-execute the handler.

Schedule prune via `php artisan http-basics:prune-idempotency` or Laravel's
`model:prune` on `Qiick\HttpBasics\Idempotency\IdempotencyRecord`.
