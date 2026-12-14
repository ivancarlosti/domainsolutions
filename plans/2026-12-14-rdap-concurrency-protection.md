# RDAP concurrency protection and PHP-FPM pool sizing

- **Date:** 2026-12-14
- **Status:** Implemented
- **Scope:** `src/Http/`, `src/Tools/RdapClient.php`, `src/Api/`, `src/ServiceFactory.php`,
  `src/Settings/SettingsRepository.php`, `public/settings.php`, `public/api.php`,
  `Dockerfile`, `locales/*.json`, `docs/`, `tests/run.php`

## Context

A burst of 60 requests/minute from n8n to `/api/v1/tools/rdap` combined with slow
external RDAP calls occupied all five default PHP-FPM workers. The application
had no cross-process concurrency limit, cached nothing, used a 15 s timeout with
retries/429 backoffs and could keep a worker busy for a long time per lookup.
The upstream image also ships PHP-FPM with `pm.max_children = 5`.

## Goal

1. Bound concurrent external RDAP calls across PHP-FPM workers.
2. Return bounded backpressure instead of keeping workers blocked.
3. Reuse successful RDAP responses and deduplicate in-flight identical lookups.
4. Reduce per-request timeout/retry exposure and expose the limits in Settings.
5. Raise the container PHP-FPM pool and `pm.max_requests`.

## Implementation

- `src/Http/RequestGate.php` — flock-based cross-process slot gate and exclusive
  single-flight lock with a bounded wait; throws `RequestBusyException`.
- `src/Http/ResponseCache.php` — atomic file cache with TTL, 2 MB cap and corrupt
  entry cleanup under `var/http/cache`.
- `src/Http/CurlHttpClient.php` — supports `gate` and `cache` request options,
  checks the cache before opening sockets, single-flights cache misses, and only
  caches GET responses with status 200-399 that allow caching.
- `src/Tools/RdapClient.php` — defaults to concurrency 2, queue wait 500 ms,
  cache TTL 300 s, timeout 8 s, no retries; maps busy gates to `rate_limited`.
- `src/Api/ApiRouter.php` / `public/api.php` — maps tool `rate_limited` to HTTP
  429 with a `Retry-After` header.
- `Settings` — new runtime keys `rdap_max_concurrency`, `rdap_queue_wait_ms`,
  `rdap_cache_ttl_seconds`, `rdap_timeout_seconds`, validated on the Settings page.
- `Dockerfile` — `zzz-app.conf` sets `pm.max_children = 20`,
  `pm.max_requests = 500`, 3 start servers and 2-6 spare servers.
- Docs, all seven locales and unit tests updated.

## Risks

- Bursts beyond the configured RDAP capacity now receive HTTP 429 instead of
  slow 502s; clients must retry with backoff using `Retry-After`.
- `var/` must be writable by the PHP-FPM user for the gate/cache; if it is not,
  the gate/cache fail open and log an error instead of breaking RDAP completely.
- A custom deployment with a separate PHP-FPM pool (for example `dns`) must
  still apply the larger `pm.max_children` and `pm.max_requests` values there.
