# Laravel HTTP Basics repository rules

Read before changing request IDs, localization, security headers, idempotency, HTTP error formats, schema contracts or middleware tests.

- Use the [public API](../public-api.md), [stored formats](../stored-formats.md), [reference schema](../reference-schema.md) and [security checklist](../security-checklist.md) for affected contracts. Products own their error enums, middleware wiring and any product-managed copy of the idempotency migration.
- Follow the deterministic test and security regression rules in [CONTRIBUTING.md](../../CONTRIBUTING.md). CI exercises the middleware stack over real HTTP against a local Testbench app on Laravel 12 and 13.
- Run the [development checks](../../README.md#development). The `bash scripts/mutate-per-class.sh` gate requires 95% for each class with mutants. Pull requests measure changed production files. Full CI runs measure the whole source tree, including shipped test fakes.
