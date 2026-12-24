### Fixed

- **Idempotency fingerprint.** Reordering JSON object keys or query parameters that PHP compares as equal numbers, such as `10` and `1e1`, no longer answers `422 idempotency_payload_mismatch` on a retry.

### Upgrade notes

- The fingerprint changes for JSON objects and query strings with numeric names, such as `{"9": 1, "10": 2}`. A retry of such a request that was first sent before the upgrade answers `422 idempotency_payload_mismatch` until its record expires (24 hours by default). It is never run twice.
