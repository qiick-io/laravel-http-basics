### Security

- **Request ID.** Trusted proxy entries too wide to name a proxy no longer bypass `request_id.trust_wildcard_proxies`: `REMOTE_ADDR`, and ranges shorter than `/8` for IPv4 or `/16` for IPv6, such as `0.0.0.0/0` or `0.0.0.0/1` with `128.0.0.0/1`. They match every client, or can together, so a client could choose its own `X-Request-Id`. Other proxies in the same list stay trusted, and so do local IPv6 ranges (`fc00::/7`, `fe80::/10`).

### Upgrade notes

- If the app trusts proxies with `REMOTE_ADDR` or such a range and must keep the inbound `X-Request-Id`, set `http-basics.request_id.trust_wildcard_proxies` to `true`, or list the real proxy addresses.
