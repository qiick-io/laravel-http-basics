# 0002 Idempotency-Key lives outside api-keys

## Status

Accepted

## Date

2026-11-20

## Context

Idempotent writes need middleware, storage and locks. The API keys package is deliberately contract-only and must not grow those concerns.

## Decision

`Idempotency-Key` handling lives here: middleware, store interface, cache and database store options, and atomic locks. The idempotency bucket is the credential when one is present, otherwise a configurable pseudonymous bucket for anonymous writes.

## Alternatives considered

- Put idempotency inside `qiick/laravel-api-keys`: rejected by that package's contract boundary.
- Leave each product to invent a store: rejected; replay bugs are expensive and repeated.

## Consequences

API authentication packages stay free of HTTP middleware. Products wire the middleware on the routes that need replay protection and run `http-basics:check` after migrate.

## Links

- Related: [0003 Idempotency handler budget](0003-idempotency-handler-budget.md)
