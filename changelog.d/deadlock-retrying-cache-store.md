### Added

- **`deadlock-retrying-database` cache driver.** Parallel requests to throttled endpoints could answer 500 when a rate limit window expired, because Laravel's `database` cache store deadlocks on MySQL and reports a locked database on SQLite. The opt-in driver sends the refused write again. A write that keeps failing still throws, so no request passes a limit because its store is busy.

### Upgrade notes

- Apps that cache in their database: set the driver of that store in `config/cache.php` to `deadlock-retrying-database`. No migration is required.
