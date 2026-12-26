# Stored digests

Every digest the package stores names its algorithm and its format version, so a later algorithm change needs no table migration. The store writes only the current forms and reads every form this page lists; a form it cannot read fails closed: it never runs the operation again and never replays. The package stores no encrypted value.

## Idempotency key (`idempotency_records.key_hash`, cache keys)

| Where | Form |
| --- | --- |
| database `key_hash` (`varchar(255)`) | `v2:sha256:<64 hex>` (74 characters) |
| database `key_hash` of an erased row | `v2:tombstone:hmac-sha256:<64 hex>`: HMAC-SHA-256 of the bucket, LF and the `key_hash`, keyed with `APP_KEY`, with a null `bucket` |
| database `key_hash` of an erased row whose key hash was unreadable | `v2:tombstone-bucket:hmac-sha256:<64 hex>`: HMAC-SHA-256 of the bucket alone, keyed with `APP_KEY` |
| cache record, lock (`:lock`) and seal (`:sealed`) keys, both stores | `http-basics:v1:<bucket>:<64 hex>`, pinned (`v1` = SHA-256 of the key) |

Fail closed:

- A live row of the bucket whose `key_hash` is in any other form (another tag, or the current tag without 64 lowercase hex digits), or a live bucket tombstone, may be the requested key, so every claim that would write in that bucket (first claim, stale or expired takeover) answers `409` until the row expires.
- A stored generated boolean and its bucket/expiry index identify unreadable hashes without scanning the live claims.
- A takeover updates the row only while it still has the id, bucket, `key_hash`, lease and status the claim read under its lock, so it never replaces a completion either. Erasure does not take that lock; if it tombstoned the row in between, or another claim took it, the update matches nothing and the claim answers `409` instead of running.
- A fingerprint passed to `claim()` in a form this release cannot compute is answered as not replayable and never written.
- Erasure (both modes) leaves the row as a tombstone until its `expires_at`: no bucket, owner, path, fingerprint, lease or response, and a keyed `key_hash` that only the app key, the bucket and the original key can rebuild, so guessable buckets and keys alone do not link it to anyone. A retry finds it (under `APP_KEY` or any of `APP_PREVIOUS_KEYS`) and is answered as not replayable instead of running again; after expiry the key may be claimed and prune removes what is left. Erasure refuses to run without an active `APP_KEY`; previous keys only match older tombstones. Rotating `APP_KEY` without keeping the old one in `APP_PREVIOUS_KEYS` lets a retry of a key erased in the last `ttl_seconds` run again.
- The cache namespace has no index to scan, so a record written under another namespace cannot be detected: never roll back across a change of the cache key.

## Request fingerprint (`idempotency_records.fingerprint`, cache record `fingerprint`)

| Form | Read as |
| --- | --- |
| `v2:sha256:<64 hex>` (current, `Fingerprinter::VERSION` 2) | compared byte for byte with this request's fingerprint |
| untagged value from a custom caller of the store | compared byte for byte |
| any other `v<n>:` form, stored or passed in | not computable: answered as not replayable, never taken over, also while the record is in progress |

The JSON body component retains the canonical JSON encoding. With JSON
enforcement disabled, other media types use a `non-json:` body component with a
SHA-256 digest of the submitted bytes, parsed fields and upload identities.
Multipart POST supplies its parsed parts in place of the raw stream. File
identity includes the client path, client MIME type and a SHA-256 content digest.
Parsed field and file entries retain their order, including within nested arrays.
Changing that order changes the fingerprint. When a raw body is available, its
bytes must also match, so reordering fields in an encoded body can cause a
payload mismatch even if the application parses the same field values.
A JSON integer outside the 64-bit range has the same fingerprint as a string with the
same digits: `{"amount":12345678901234567890}` and `{"amount":"12345678901234567890"}`
match, so a retry that switches between the two replays the stored response instead
of answering a payload mismatch.
The prefix prevents a match with non-JSON requests fingerprinted by earlier betas.

## Database row and body

The database store writes `schema_version = 1` and `body_encoding = 'utf-8'`. A
body that contains a NUL byte is written as base64 with `body_encoding = 'base64'`,
because PostgreSQL text columns cannot hold that byte. When a replay header is not
valid UTF-8, which JSON cannot hold, the row gets `schema_version = 2` and every value
in `headers_json` is base64. Releases that read only version 1 refuse such a row
instead of replaying encoded headers. A live row with any other
version or encoding answers `idempotency_not_replayable` before its payload is read
or its lease can be taken over. The cache store enforces the replay record's payload
version separately.

## Rolling out a format change

- **1.0 pre-releases:** drain the affected idempotent writes and deploy every instance together with the rebuilt table. Previous betas use a different storage contract and can miss live claims. Follow the upgrade runbook before crossing the beta boundary in either direction.
- **After 1.0:** a new form rolls out reader first. Release N reads the new form (`key_hash` lookup, `Fingerprinter::matchesStored()`) and still writes the current one; release N+1 writes the new form once no instance of an earlier release runs. Rolling back from N+1 to N is safe; a rollback further back is not supported. Keep the old form readable until every record written with it has expired (`ttl_seconds`, 24 hours by default). A cache key change additionally keeps locking the old key until then, so both forms contend for one lock.

## Buckets (`idempotency_records.bucket`, cache keys)

The package writes these bucket forms:

- A product resolver's bucket as supplied, up to 128 bytes and outside the generated prefixes.
- `v1:sha256:<64 hex>` of a longer product bucket or one beginning with a generated prefix.
- `v1:anonymous:hmac-sha256:<64 hex>` of the configured components joined by LF, keyed with `HTTP_BASICS_IDEMPOTENCY_ANON_SECRET`.
- `v1:organisation:sha256:<64 hex>` of the canonical organisation UUID, LF and the credential or anonymous bucket. This is the bucket used for claims, locks and replay when trusted middleware supplies an organisation UUID.

**Rotating the anonymous secret (or changing a bucket form):** the new bucket of a request differs from the old one, so a retry after the switch does not see a claim made before it and may run the operation again, and the bucket is also part of the fingerprint. Rotate with an expiry drain: switch in a quiet window, and accept that an anonymous retry of a request made in the `ttl_seconds` before the switch is not de-duplicated. The package keeps no previous secret on purpose: anonymous idempotency is best-effort de-duplication, never an identity boundary, and authenticated buckets are not affected.
