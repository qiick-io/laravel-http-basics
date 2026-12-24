### Security

- **Request ID.** `REMOTE_ADDR` and `/0` ranges such as `0.0.0.0/0` in the trusted proxies no longer bypass `request_id.trust_wildcard_proxies`. They match every client, like `*`, so a client could choose its own `X-Request-Id`. Proxies named in the same list stay trusted.

### Upgrade notes

- If the app trusts proxies with `REMOTE_ADDR` or a `/0` range and must keep the inbound `X-Request-Id`, set `http-basics.request_id.trust_wildcard_proxies` to `true`, or list the real proxy addresses.
