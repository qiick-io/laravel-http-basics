### Fixed

- **README.** The `shouldRenderJsonWhen` recipe now includes `api`, so `GET /api` no longer answers an HTML 404. The README also says that 4xx responses are replayed, that `php artisan down --render` pages carry no package headers, that the idempotency middleware ignores methods outside `idempotency.methods`, and that a published migration does not run twice.

### Upgrade notes

- If the app copied the `shouldRenderJsonWhen` recipe, add `'api'` to its list.
