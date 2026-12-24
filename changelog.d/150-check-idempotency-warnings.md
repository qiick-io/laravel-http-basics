### Added

- **`http-basics:check` warnings.** The command warns when idempotency uses the `array` driver (outside tests) or the `null` cache driver. They share no locks or records between requests, so a keyed request could run twice or answer 503 while the check reported ready. It also lists the routes where `HandleIdempotencyMiddleware` does nothing because `idempotency.methods` leaves out their method, such as PUT. The exit code does not change.
