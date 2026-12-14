# Privacy: laravel-http-basics

This page describes what the package stores so a product can write its own
controller-level privacy notice. The product remains the controller: it decides
the legal basis, retention period and what it discloses for each request.
When a product enables the idempotency middleware, its default Laravel cache
store can hold personal data in the replay payload and credential bucket.

## Records of processing

| Activity | Purpose | Legal basis (Art. 6) | Categories of people | Categories of data | Recipients | Transfers outside the EEA | Retention |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Idempotency claim and replay (optional database adapter) | Make a retried API request safe and return its original response | The product's contract or legitimate-interest basis; the operator records it | Authenticated users and holders of machine credentials | User id, public ids, organisation id, opaque bucket, method, path, request id, trace id, status, timestamps and limited metadata | The product's application and database only; no package-initiated outbound destination | None by this package; the operator's database host decides | The configured `idempotency.ttl_seconds`; `http-basics:prune-idempotency` deletes expired rows |
| Idempotency claim and replay (default cache adapter) | De-duplicate API writes and return the original response | Same as the database claim | Same as the database claim | Cache key with the bucket and a digest of the idempotency key, response status, allowlisted headers and the full replayable response body | The configured Laravel cache | The cache host selected by the operator determines location | Configured `idempotency.ttl_seconds` |
| Replay seal (cache) | Mark a key unreplayable after its response | Same as the idempotency claim | Same as the claim | Bucket, idempotency-key digest and a boolean marker | The configured Laravel cache only | None by this package | Cache TTL |

Both adapters keep the full response body and allowlisted headers for completed,
replayable responses. Successful claims on routes marked `replayable=false`
retain a marker without the response payload.

## Privacy by default

- The database adapter is optional; the cache adapter is the default. Publishing
  the migration does not enable it.
- The user id, credential and organisation public ids, request id, trace id and
  metadata are all optional in the claim context. A product fills only what its
  own flow needs. Set the canonical subject model for user-id attribution and
  provide credential and organisation UUIDs through trusted middleware.
- Metadata is restricted to non-secret namespaced values; `tracestate` and
  secrets are refused.
- The shortest retention the product configures governs both adapters: database
  rows expire at `expires_at` and the package schedules hourly pruning; cache entries expire
  through their TTL.
- No telemetry is sent. Nothing leaves the server unless the operator configures
  a cache or database connection elsewhere.

## Export and erasure

The product exports personal data through its own Art. 15 / 20 screen or
`<app>:export-personal-data` command. Its orchestrator resolves
`Qiick\HttpBasics\Export\HttpBasicsExporter` from the container without arguments
and calls `export($userId, $userPublicId, $publicIds, $organisationId)`. The
package returns UTF-8 JSON, one object per store:

```json
{
  "idempotency_records": {"basis": "observed", "rows": []},
  "cache:<name>": {"basis": "observed", "rows": []}
}
```

Every store is `observed`: it holds operational metadata the package recorded,
not data the person provided under consent or contract, so it serves an Art. 15
access answer but not an Art. 20 portability answer. Full rows are returned only
for records the person owns: their `user_id`, or no `user_id` and their credential
public id (API-key traffic without a signed-in user). A claim matched by the
person's credential but carrying another `user_id` belongs to someone else: the
exporter returns a reference
with the operation id, method, status and timestamps, never the other subject's
bucket, path, scope, metadata or request ids.

The default cache adapter cannot export or erase entries by subject. It keeps
replay entries under `http-basics:v1:<bucket>:<key digest>` until their TTL
expires. Use the database adapter when a product needs ownership-based export
and erasure. Its export omits internal digests, leases, replay headers and replay
bodies. The exporter performs a read-only query and logs no personal data.

Erasure goes through the product's erasure orchestrator and
`Qiick\HttpBasics\Erasure\HttpBasicsEraser`, using the same store inventory and
subject filter. The product decides what to disclose, answers within one month,
tells Art. 19 recipients, and checks Art. 17(3) exceptions before erasing.
