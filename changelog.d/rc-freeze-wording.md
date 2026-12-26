### Changed

- **Docs.** `docs/public-api.md` now says that migrations are forward-only since the first release candidate, as the README and the migration already did. The README and `CredentialBucketResolverContract` say that the bucket must name the credential and never be the secret itself, because it is stored in clear and exported. The published config explains why `idempotency.anonymous.components` should keep `ip`.
