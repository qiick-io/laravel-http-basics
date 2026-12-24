### Changed

- **Config validation.** Boot and `http-basics:check` now refuse values that used to do nothing or switch a protection off without a hint: `security.x_frame_options` other than `DENY` or `SAMEORIGIN`, `api_routes` that is not a non-empty list of strings, negative limits in `uploads.contexts`, and `request_id.outbound.allowed_hosts` entries that can never match, such as `*.example.com` or `http://api.example.com`.

### Upgrade notes

- Run `php artisan http-basics:check` before deploying. It names each value to correct. For `HTTP_BASICS_OUTBOUND_HOSTS`, list each host by name.
