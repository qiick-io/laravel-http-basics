### Fixed

- **Idempotency on the database store.** When the headers of a response cannot be encoded, for example because of a header name that is not valid UTF-8, the key is now sealed, so a retry never runs the handler again.
