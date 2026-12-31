# Security Policy

## Supported versions

| Version | Security fixes | Supported until |
| --- | --- | --- |
| `1.x` (latest major, from `1.0.0`) | Yes, as a patch release | 6 months after the next major version ships |
| Latest pre-release | Fixed in the next pre-release (not a supported line) | none |
| Older pre-releases and untagged `develop` | No: upgrade to the latest release | ended |

> **Maintainers:** When a new major ships, add a row for the previous one with "Yes, security fixes only" and its end date (YYYY-MM-DD).

One major line supports several Laravel versions for as long as that is easy:
today Laravel 12 and 13. Laravel 14 is added in a minor release when it ships.
When keeping the oldest Laravel version becomes a burden, a new major version
requires a newer one. There are never two full lines.

The current major version gets every fix. When the next one ships, the
previous major version gets security fixes only, for 6 months and never past
the end of
[security support](https://laravel.com/docs/releases#support-policy) of the
newest Laravel version it supports. The table then gives that end as a
calendar date, which is never moved to an earlier day.

## Security updates

A fix ships free of charge as a separate security release: a patch on every
supported line, never bundled with new features, with a `Security` entry in the
changelog. Every fix is published in a GitHub security advisory with a CVE ID,
requested from GitHub before the advisory is published, so the GitHub Advisory
Database, Dependabot and `composer audit` tell operators. Watch this repository's
releases and security advisories, or enable Composer dependency alerts, to hear
of a fix the day it ships.

Every release attaches a CycloneDX SBOM and a source archive with build
provenance, verifiable with `gh attestation verify`.

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's private vulnerability reporting
("Report a vulnerability" on the Security tab of
`qiick-io/laravel-http-basics`). We aim to acknowledge reports within 72 hours.

This package is an HTTP boundary shared by every qiick product. Reports about
request-id spoofing / log injection, locale or `Vary` cache poisoning, security
header bypass, idempotency cross-credential replay, lease/takeover races,
anonymous-bucket secret leakage, or storage of secret-bearing / streamed
responses are treated as critical.

Coordinate disclosure with `qiick/laravel-api-keys` and `qiick/laravel-outbound`
when a finding spans packages.

## Trusted release path

Tagged releases are cut from `main` with GitHub attestations / build provenance
where available. Packagist publish happens only after the maintainer’s explicit approval. Never
trust an untagged `develop` commit as a production dependency.

## Anonymous idempotency secret

When `http-basics.idempotency.anonymous.enabled` is on, rotate
`HTTP_BASICS_IDEMPOTENCY_ANON_SECRET` (≥ 32 bytes) deliberately: rotation
invalidates existing anonymous records.
