# Reference schema: idempotency records

Optional database store for `Idempotency-Key`. The package migration loads by
default when `idempotency.store` is `database`. The `migrations.load` setting can
override this. Run:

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

Publishing keeps the basename
`2026_11_22_000001_create_idempotency_records_table.php` on every run.
The first release candidate freezes the create migration. Tests load the same migration.
The database adapter needs SQLite 3.31.0 or later for its stored generated
column. [SQLite generated columns](https://www.sqlite.org/gencol.html#compatibility)

| Column | Type | Notes |
| --- | --- | --- |
| `id` | bigint PK | Internal only |
| `public_id` | `uuid` null, unique | UUIDv7 stamped with the claim time and exposed as the operation ID. A takeover gets a new one. Erasure clears it when anonymising a row. |
| `bucket` | `varchar(255)` null, binary NO PAD collation on MySQL (`utf8mb4_0900_bin`, MySQL 8.0+) and MariaDB (`utf8mb4_nopad_bin`) | Server-side credential or anonymous bucket, compared byte for byte on every engine. Generated buckets name their version and algorithm. The organisation UUID enters the bucket when supplied by trusted middleware. Null marks an erased row (a tombstone that a retry still finds by its `key_hash`). |
| `user_id` | `varchar(255)` null, indexed | Canonical subject model's auth identifier, without a user-table dependency. Uses the same comparison as `bucket`. |
| `organisation_id` | UUID null, indexed | Lowercase server-resolved scope for claims, replay, erasure and export. Null marks an unscoped claim. |
| `credential_public_id` | `uuid` null, indexed | Canonical lowercase principal or key UUID from `IdempotencyContextData::$credentialPublicId`. |
| `key_hash` | `varchar(255)`, same binary collation as `bucket` | `v2:sha256:<hex>` of the client key, or a tagged HMAC tombstone after erasure ([stored-formats.md](./stored-formats.md)) |
| `is_v2_key_hash` | Stored generated boolean | True when `key_hash` is exactly `v2:sha256:` plus 64 lowercase hex characters. Indexed with `bucket` and `expires_at` so live unknown hashes can be located with an index range lookup. |
| `key_format` | `varchar(16)` | `uuid` or `sf-string`, from the claim context |
| `method` | `varchar(16)` | HTTP method |
| `path` | `varchar(2048)` | Raw `getPathInfo()` |
| `fingerprint` | `varchar(255)` | `v2:sha256:<hex>` request fingerprint (method, path+query, normalized media type, bucket, body, served locale on API routes) |
| `fingerprint_version` | `smallint`, default `2` | `IdempotencyContextData::$fingerprintVersion` (`Fingerprinter::VERSION`); version 2 uses form query semantics and includes the media type in lower case, without parameters |
| `lease` | `varchar(255)` | Opaque owner token, currently 64 hex characters (NOT NULL) |
| `status` | `varchar(32)`, default `in_progress` | `in_progress` / `completed` |
| `status_code` | `smallint` null | Completed replayable responses only |
| `headers_json` | `text` null | Allowlisted replay headers (`Idempotent-Replayed` is never stored); see `schema_version` for the value encoding |
| `body` | `longText` null | Capped by `max_response_bytes` (request bodies use `max_body_bytes`) |
| `body_encoding` | `varchar(16)`, default `utf-8` | `utf-8`, or `base64` for a body that contains a NUL byte. The store rejects unknown encodings on live rows |
| `request_id` | `varchar(128)` null | `X-Request-Id` of the claiming request; null when the id does not match the request-id pattern |
| `trace_id` | `char(32)` null, indexed | W3C trace-id, lowercase hex; empty until a trace-context module fills it (indexed now so 1.0 needs no later index on a hot table) |
| `metadata` | Laravel `json()` null | Namespaced keys with plain values, up to 4 KiB. Limited to non-secret values and excludes `tracestate`. |
| `schema_version` | `smallint`, default `1` | 1, or 2 when `headers_json` holds base64 values because a header is not valid UTF-8. The store rejects unknown versions on live rows |
| `completed_at` | `datetime` null | Set when the response is stored or the key sealed (UTC) |
| `created_at`, `updated_at` | `datetime` NOT NULL | Written as UTC by PHP; no database default |
| `expires_at` | `datetime` | Future-dated; enforced on read; index for prune |

`key_hash`, `fingerprint` and `lease` are `varchar`, not `char`: PostgreSQL right-pads
`CHAR` values shorter than the column, so equality comparisons on them break.
`key_hash` and `fingerprint` hold tagged digests (`v2:sha256:<hex>`, 74 characters; an
erased row's `key_hash` uses a tagged HMAC) in 255 characters,
so a tagged SHA-512 (138) fits without a migration. `lease` is 64 hex characters.

The package's cache keys stay `http-basics:v1:<bucket>:<sha256 hex of the key>` (the
bare digest, not the tagged `key_hash`); locks add `:lock` and seals `:sealed`. `v1`
names the key-format version and SHA-256, not a row schema version
([stored-formats.md](./stored-formats.md)).

**Unique** `(bucket, key_hash)`. **Indexes** `expires_at`, `organisation_id`,
`user_id`, `credential_public_id`, `trace_id` and `(bucket, is_v2_key_hash, expires_at)`. Every date column is `dateTime` on
all engines: MySQL `TIMESTAMP` stops working in 2038. `created_at` and `updated_at`
are NOT NULL with no database default; the store supplies UTC timestamps from PHP.

Completed rows with `body` and `status_code` both null are **unreplayable**: the
handler ran but the response could not be stored (or exceeded `max_response_bytes`).
Retries return `409 idempotency_not_replayable` and never re-execute the handler.

Schedule prune via `php artisan http-basics:prune-idempotency` or Laravel's
`model:prune` on `Qiick\HttpBasics\Idempotency\IdempotencyRecord`.
