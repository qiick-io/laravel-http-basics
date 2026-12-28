### Fixed

- **Idempotency on the cache store.** When the in-progress record was gone after the handler had run, for example after `php artisan cache:clear` during a deploy or an eviction, the client got a 503 with `Retry-After` and its retry ran the handler again. The store now tries to write the `:sealed` marker, as it does when it cannot read the record. Once it is written, the retry answers `idempotency_not_replayable`.
- **Late seal after a takeover, both stores.** A claimant that outlived its lock could write the `:sealed` marker after another request had taken the key over and completed it, and retries then got `idempotency_not_replayable` instead of the stored response. A completed record now answers before the marker.
