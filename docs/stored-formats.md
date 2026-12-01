# Stored digests

Every digest the package stores names its algorithm and its format version, so a later algorithm change needs no table migration. The store writes only the current forms and reads every form this page lists; a form it cannot read fails closed: it never runs the operation again and never replays. The package stores no encrypted value.

## Idempotency key (`idempotency_records.key_hash`, cache keys)

| Where | Form |
| --- | --- |
| database `key_hash` (`varchar(255)`) | `v2:sha256:<64 hex>` (74 characters) |
| database `key_hash` of an erased row | `v2:tombstone:sha256:<64 hex>` of the bucket, LF and the `key_hash`, with a null `bucket` |
| cache record, lock (`:lock`) and seal (`:sealed`) keys, both stores | `http-basics:v1:<bucket>:<64 hex>`, pinned (`v1` = SHA-256 of the key) |

Fail closed:

- A live row of the bucket whose `key_hash` is in any other form may be the requested key, so a new claim in that bucket answers `409` until the row expires.
- Erasure (both modes) leaves the row as a tombstone until its `expires_at`: no bucket, owner, path, fingerprint, lease or response, and a `key_hash` that only the original key and bucket can rebuild. A retry finds it and is answered as not replayable instead of running again; after expiry the key may be claimed and prune removes what is left.
- The cache namespace has no index to scan, so a record written under another namespace cannot be detected: never roll back across a change of the cache key.

## Request fingerprint (`idempotency_records.fingerprint`, cache record `fingerprint`)

| Form | Read as |
| --- | --- |
| `v2:sha256:<64 hex>` (current, `Fingerprinter::VERSION` 2) | compared byte for byte with this request's fingerprint |
| untagged value from a custom caller of the store | compared byte for byte |
| any other `v<n>:` form, stored or passed in | not computable: answered as not replayable, never taken over, also while the record is in progress |

## Rolling out a format change

- **1.0 pre-releases (this change):** deploy every instance at once, with the rebuilt table, and never roll back across this release. Previous betas cannot read the new rows: they look up the bare digest, so they would miss a live claim and run its operation again, and they compare fingerprints in the old form.
- **After 1.0:** a new form rolls out reader first. Release N reads the new form (`key_hash` lookup, `Fingerprinter::matchesStored()`) and still writes the current one; release N+1 writes the new form once no instance of an earlier release runs. Rolling back from N+1 to N is safe; a rollback further back is not supported. Keep the old form readable until every record written with it has expired (`ttl_seconds`, 24 hours by default). A cache key change additionally keeps locking the old key until then, so both forms contend for one lock.

## Buckets (`idempotency_records.bucket`, cache keys)

`bucket_version` 1 covers every form written today; all are pinned:

- a product resolver's bucket as is, up to 128 characters;
- `sha256:<64 hex>` of a longer product bucket (the column is `varchar(255)`, so a longer tagged digest fits);
- `anon:<64 hex>`: HMAC-SHA-256 of the configured components joined by LF, keyed with `HTTP_BASICS_IDEMPOTENCY_ANON_SECRET`.

**Rotating the anonymous secret (or changing a bucket form):** the new bucket of a request differs from the old one, so a retry after the switch does not see a claim made before it and may run the operation again, and the bucket is also part of the fingerprint. Rotate with an expiry drain: switch in a quiet window, and accept that an anonymous retry of a request made in the `ttl_seconds` before the switch is not de-duplicated. The package keeps no previous secret on purpose: anonymous idempotency is best-effort de-duplication, never an identity boundary, and authenticated buckets are not affected.
