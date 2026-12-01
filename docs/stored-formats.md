# Stored digests

Every digest the package stores names its algorithm and its format version, so a later algorithm change needs no table migration and values written before the change keep working during the transition. A reader that meets a tagged form it cannot compute fails closed: it neither replays the stored response nor runs the operation again. The package stores no encrypted value.

## Idempotency key (`idempotency_records.key_hash`, cache keys)

| Where | Current form | Legacy form still read |
| --- | --- | --- |
| database `key_hash` (`varchar(128)`) | `v2:sha256:<64 hex>` (74 characters) | bare SHA-256 hex, beta.2 and earlier |
| cache record, lock (`:lock`) and seal (`:sealed`) keys, both stores | `http-basics:v1:<bucket>:<64 hex>`, pinned (`v1` = SHA-256) | none |

Every database operation (claim, takeover, complete, seal, abandon) matches a row under any listed form of the key through `IdempotencyScope::keyHashes()`. A takeover rewrites a legacy `key_hash` in the current form. The two forms cannot both hold a claim: every claim on a key, in either store and either form, takes the same cache lock, derived from the pinned v1 cache key. Erasure maps both forms to the same `:sealed` marker; a form it does not know (a row of a newer release) is still erased, and its marker expires with `cache_ttl`.

**Changing the digest:** add the new form first in `IdempotencyScope::keyHashes()`, keep the old forms after it, keep the v1 cache key (or look up and lock both namespaces) until every claim of the old release has expired (`ttl_seconds`, 24 hours by default), then drop the old form.

## Request fingerprint (`idempotency_records.fingerprint`, cache record `fingerprint`)

| Form | Read as |
| --- | --- |
| `v2:sha256:<64 hex>` (current, `Fingerprinter::VERSION` 2) | compared with this request's fingerprint |
| bare SHA-256 hex (beta.2 and earlier) | material version from the row's `fingerprint_version` (database) or 2 (cache), then compared |
| any other `v<n>:<algorithm>:` form, or bare hex of material version 1 (never in a tag) | not computable: answered as not replayable |

A custom store that keeps the fingerprint as an opaque string compares it byte for byte, as before. **Changing the material or digest:** bump `Fingerprinter::VERSION` and keep the previous canonicalizer reachable from `Fingerprinter::matchesStored()` until every record fingerprinted with it has expired.

## Buckets (`idempotency_records.bucket`, cache keys)

`bucket_version` 1 covers every form written today; all are pinned:

- a product resolver's bucket as is, up to 128 characters;
- `sha256:<64 hex>` of a longer product bucket (the column is `varchar(255)`, so a longer tagged digest fits);
- `anon:<64 hex>`: HMAC-SHA-256 of the configured components joined by LF, keyed with `HTTP_BASICS_IDEMPOTENCY_ANON_SECRET`.

**Rotating the anonymous secret (or changing a bucket form):** the new bucket of a request differs from the old one, so a retry after the switch does not see a claim made before it and may run the operation again, and the bucket is also part of the fingerprint. Rotate with an expiry drain: switch in a quiet window, and accept that an anonymous retry of a request made in the `ttl_seconds` before the switch is not de-duplicated. The package keeps no previous secret on purpose: anonymous idempotency is best-effort de-duplication, never an identity boundary, and authenticated buckets are not affected.
