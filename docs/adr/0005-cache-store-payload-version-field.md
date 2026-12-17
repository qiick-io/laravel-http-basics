# 0005 Cache-store payload version field

## Status

Accepted

## Date

2026-11-23

## Context

Idempotency cache payloads will evolve. An unversioned blob forces guesswork the first time the shape changes.

## Decision

Cache-store payloads carry a `v` field before 1.0, mirroring a schema version so later payload changes do not have to infer unversioned entries.

## Alternatives considered

- Infer version from presence of keys: rejected; ambiguous and fail-open under partial writes.
- Wait until the first payload change: rejected; adding `v` later breaks readers that stored unversioned entries.

## Consequences

Readers reject or migrate unknown versions explicitly. The field is small and present on every new sealed claim.

## Links

- Related: [0002 Idempotency-Key lives outside api-keys](0002-idempotency-key-lives-outside-api-keys.md)
