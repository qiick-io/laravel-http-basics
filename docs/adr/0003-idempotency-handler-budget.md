# 0003 Idempotency handler budget

## Status

Accepted

## Date

2026-11-27

## Context

A handler that runs longer than the lock TTL can lose the claim while side effects continue, which breaks replay safety.

## Decision

`max_handler_seconds` stays in 1.0 as the replay budget. The middleware measures the handler with a monotonic clock. When the handler returns past the budget, it attempts to seal the claim without a response and returns 503. Deployment validation requires the budget to be below the lock TTL. Application runtimes still own hard execution deadlines below that TTL.

## Alternatives considered

- Drop the budget and rely only on lock expiry: rejected; over-budget success responses are unsafe to cache as replays.
- Make the budget equal to the lock TTL: rejected; validators require headroom.

## Consequences

Products protect side effects with their own operation keys or idempotent downstream calls. Coverage tests exercise an over-budget handler.

## Links

- Related: [0002 Idempotency-Key lives outside api-keys](0002-idempotency-key-lives-outside-api-keys.md)
