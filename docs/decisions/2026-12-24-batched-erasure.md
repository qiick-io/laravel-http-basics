# 2026-12-24: Batched erasure

`HttpBasicsEraser` commits every 250 records instead of using one transaction for the
whole subject. This is an exception to rule 2 of the
[fleet erasure standard](../agents/erasure.md) ("one transaction per package"), whose
suite cannot see it because it seeds fewer records than one batch.

One transaction does not scale here. A machine credential with 100,000 records in the
retention window took 64 seconds and locked every record until the end. Past a queue
job's timeout it rolled back and started over on every retry, so it could never finish.

A partial run is safe. Each batch leaves complete tombstones, and their seals are
forgotten right after its commit. Erased records no longer match the subject, so the next
run continues with the rest. `SubjectErasedEvent` is dispatched only by the run that
finishes. Inside a caller's transaction the batches are savepoints, so the caller can still
roll everything back.
