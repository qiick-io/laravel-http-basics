# 0001 Shared HTTP runtime package

## Status

Accepted

## Date

2026-11-20

## Context

Every product needed the same trusted request id, language negotiation, security headers and idempotent write helpers. Copies of that runtime were starting to diverge.

## Decision

`qiick/laravel-http-basics` holds the shared HTTP runtime: trusted `X-Request-Id`, `Accept-Language` / `Content-Language` negotiation, configurable security headers, `Idempotency-Key` middleware plus store, and thin helpers for fleet error augmentation and API JSON classification. It is Illuminate-only and not a full API framework. Products keep their own error enums and business routes.

## Alternatives considered

- Standards-pack recipes only: rejected for runtime code that must execute identically.
- Fold idempotency into `qiick/laravel-api-keys`: rejected; that package forbids middleware and tables.

## Consequences

Products adopt one middleware stack and one check command. Trace Context, Reporting-Endpoints refinements and similar additive headers may land in 1.x without breaking 1.0.

## Links

- Fleet: [Shared packages](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
