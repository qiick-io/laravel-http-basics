### Fixed

- **Idempotency on the cache store.** When the in-progress record was gone after the handler had run, for example after `php artisan cache:clear` during a deploy or an eviction, the client got a 503 with `Retry-After` and its retry ran the handler again. The store now writes the `:sealed` marker, as it does when it cannot read the record, so the retry answers `idempotency_not_replayable`.
