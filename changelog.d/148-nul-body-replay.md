### Fixed

- **Idempotency on PostgreSQL.** A stored text response with a NUL byte was cut at that byte, so a retry got a shorter body without an error. The database store now writes such a body as base64 (`body_encoding = 'base64'`) on every engine. No migration is needed. Earlier release candidates answer `idempotency_not_replayable` for these rows.
