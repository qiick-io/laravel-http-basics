# 0004 CSP nonce seam before 1.0

## Status

Accepted

## Date

2026-11-23

## Context

Strict Content Security Policy with nonces is the safe default products are expected to adopt. Without a seam in 1.0, first adopters would keep CSP off or fork headers.

## Decision

`CspNonceProviderContract` ships before 1.0 so products can run nonce-based CSP (`nonce-source`, `'strict-dynamic'`) through the shared security headers path. Related additive headers such as Trace Context modules may wait for 1.x.

## Alternatives considered

- Defer the nonce seam to 1.x: rejected; turning CSP on later would force products to replace header wiring under a stable release.
- Hard-code one nonce implementation: rejected; products differ in how views receive nonces.

## Consequences

Products that are not ready keep CSP disabled explicitly. Adopting products bind the contract instead of patching header middleware.

## Links

- Related: [0001 Shared HTTP runtime package](0001-shared-http-runtime-package.md)
