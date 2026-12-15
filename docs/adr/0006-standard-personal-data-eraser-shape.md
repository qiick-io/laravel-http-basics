# 0006 Standard personal-data eraser shape

## Status

Accepted

## Date

2026-11-24

## Context

Idempotency records can store response bodies and headers keyed by a credential public id, which may identify a person or their key.

## Decision

`HttpBasicsEraser` follows the fleet eraser shape. It deletes idempotency rows whose credential public id matches the subject or supplied public ids, in both delete and anonymise modes. Non-enumerable cache stores are reported as kept under a short TTL bound.

## Alternatives considered

- Keep replay rows forever as audit: rejected; they are a cache, not evidence, and may hold response bodies.
- Organisation-agnostic wipe of every row: rejected; organisation-scoped erasure must limit itself to that organisation's credentials.

## Consequences

Products pass credential public ids in the erasure snapshot. Replay protection for those credentials resets after erasure.

## Links

- Fleet: [Shared packages](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
