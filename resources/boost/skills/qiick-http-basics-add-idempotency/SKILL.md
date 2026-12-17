---
name: qiick-http-basics-add-idempotency
description: Protect a write route with idempotency with Qiick Laravel HTTP Basics.
---

# Protect a write route with idempotency

1. Attach `\Qiick\HttpBasics\Idempotency\HandleIdempotencyMiddleware::class` after throttle, authentication, scope and cost middleware. On an organisation route, set `HandleIdempotencyMiddleware::ORGANISATION_ID_ATTRIBUTE` to the verified organisation UUID before this middleware runs.
2. Bind `\Qiick\HttpBasics\Contracts\CredentialBucketResolverContract` to a resolver using verified credential state. For a database-backed store, run the idempotency migration and use shared cache locks.
3. Keep the handler within its configured budget and its writes in one transaction. External effects need their own idempotency or an outbox.
4. Use the `:replayable=false` middleware parameter for responses that contain issued secrets.
5. Test a successful same-key replay, a changed payload refused with 422, and isolation between organisations. For a secret-issuing route, assert the retry returns `409 idempotency_not_replayable` and no secret.
