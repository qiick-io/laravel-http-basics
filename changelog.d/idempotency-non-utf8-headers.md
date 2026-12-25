### Fixed

- **Idempotency on the database store.** A response with a replay header that is not valid UTF-8, such as a `Location` with raw Latin-1 bytes, answered 500 after the handler had run, and a retry after the stale window ran the handler again. The store now keeps such headers as base64 (`schema_version = 2`) and replays them byte for byte.

### Upgrade notes

- No migration is needed. Earlier release candidates answer `idempotency_not_replayable` for rows with `schema_version = 2`, for example during a rolling deploy or after a rollback.
