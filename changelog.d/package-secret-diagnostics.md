### Security

- **Idempotency diagnostics.** Redact claims and replay payloads from native debug dumps and package exception arguments. Refuse native PHP serialization of these DTOs and omit raw backend causes from store errors.
