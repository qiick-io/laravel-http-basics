### Fixed

- **Idempotency on the cache store.** When the cache could not read the record after the handler had run, the key stayed in progress, and a retry after the stale window ran the handler again. The store now writes the `:sealed` marker, as it does when the write fails, so the retry answers `idempotency_not_replayable`.
