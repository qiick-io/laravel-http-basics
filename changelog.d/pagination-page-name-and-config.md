### Changed

- **Config validation.** Boot and `http-basics:check` now also refuse an `api_routes` entry of spaces only and a `request_id.outbound.allowed_hosts` entry with a trailing dot, such as `example.com.`. Neither matched the routes or host it seems to name.

### Fixed

- **Pagination `Link` header.** A nested page or cursor name such as `page[number]` no longer gives links without the page.
- **Upgrade guide.** The rc.5 notes say to set the cache driver back from `deadlock-retrying-database` to `database` before a rollback.

### Upgrade notes

- Remove the trailing dot from hosts in `HTTP_BASICS_OUTBOUND_HOSTS`, and blank entries from `api_routes`. Otherwise the app does not boot. `php artisan http-basics:check` names the key.
