# HTTP API

The public surface is intentionally small: the DDNS update endpoint, a health
probe and the authenticated `/api/v1` REST API. All other pages are
session-authenticated HTML.

## REST API (`/api/v1`)

`/api/v1` exposes the domain inventory, DDNS entries (never their secrets) and
the whole [toolbox](toolbox.md) to scripts. It is disabled until an
administrator enables it under **API access** (`manage_api.php`), so a fresh
install answers every request with `403 api_disabled`.

### Enabling and keys

1. Sign in as an administrator and open **API access**.
2. Tick **Enable the REST API** and set the rate limit and the request-log
   retention, then save.
3. Create a key with a label and, optionally, an IP allow-list. The secret is
   displayed **once** — only its SHA-256 hash and an 11-character prefix are
   stored, so it cannot be recovered later.
4. Use **Rotate** to replace a leaked secret (the old one stops working
   immediately) and **Disable** to revoke a key without deleting its history.

Keys are random 192-bit values formatted as `ds_` followed by 48 hex characters.

The allow-list accepts one IPv4/IPv6 address or CIDR range per line; empty means
"any address". Lines starting with `#` are comments. Requests from an address
that does not match receive `403 ip_not_allowed`. Private ranges are allowed on
purpose — the API is commonly called from inside the same network.

Behind a reverse proxy, set `TRUSTED_PROXIES` to the proxy address (or its CIDR
range), or simply `TRUSTED_PROXY_HOPS=1` for a single proxy. The allow-list then
sees the real client from `X-Forwarded-For` (or `X-Real-IP`), not the proxy's own
address. Without either setting every request appears to come from the proxy and
matches or misses the allow-list as a whole.

### Authentication

Send the secret in either header:

```http
Authorization: Bearer ds_0123456789abcdef0123456789abcdef0123456789abcdef
```

```http
X-API-Key: ds_0123456789abcdef0123456789abcdef0123456789abcdef
```

Authentication is required for every endpoint, including `/api/v1/meta`. The
rate limit is a sliding one-minute window per key (default 120, counted from the
request log); exceeding it returns `429 rate_limited` with the configured limit
in the message.

### Endpoints

| Method | Path | Description |
| --- | --- | --- |
| GET | `/api/v1/meta` | API name/version, the calling key (label, prefix, allow-list, limit), auth hints and the tool catalog |
| GET | `/api/v1/summary` | Domain, DDNS and alert counters |
| GET | `/api/v1/domains` | Paginated inventory; filters `provider`, `status`, `search`, `page`, `per_page` (max 100, default 25) |
| GET | `/api/v1/domains/{domain}` | One domain: provider, status, expiry, renewal, lock, nameservers |
| GET | `/api/v1/ddns` | DDNS entries without secrets; filters `search`, `enabled` |
| GET | `/api/v1/ddns/{id}` | One DDNS entry |
| GET | `/api/v1/tools` | Tool catalog with parameters and examples |
| GET/POST | `/api/v1/tools/{tool}` | Run a tool; GET reads query parameters, POST reads a JSON body |

Successful responses are `{"data": ...}` and list endpoints add `"meta"` with
pagination or filter details. Timestamps are ISO 8601 in UTC; an unknown
`status` filter is rejected instead of silently ignored.

### Tools over the API

`GET /api/v1/tools/{tool}` reuses the toolbox validators, so the parameters are
the ones documented in [toolbox.md](toolbox.md). `POST` accepts the same fields
as a JSON object (8 KB maximum):

```bash
curl -sS -X POST https://ddns.example.com/api/v1/tools/dig \
  -H "Authorization: Bearer $DS_API_KEY" \
  -H 'Content-Type: application/json' \
  -d '{"target":"example.com","type":"MX"}'
```

```bash
curl -sS "https://ddns.example.com/api/v1/tools/rdap?target=AS64500" \
  -H "X-API-Key: $DS_API_KEY"
```

A successful run returns `data` with `tool`, `target`, `summary`, `data`,
`records`, `raw` and `duration_ms`. A failed run keeps the machine-readable
error and HTTP status:

| Status | When |
| --- | --- |
| 400 | `invalid_target`, `invalid_request` — the input was rejected before any network call |
| 429 | `rate_limited` — the RDAP concurrency queue is full; retry after `Retry-After` |
| 502 | `upstream_error` — the DNS, WHOIS, RDAP or TCP endpoint failed |

RDAP tool calls are admission-controlled per server/container: excess calls wait
briefly and then return HTTP `429` with `Retry-After` instead of tying up
PHP-FPM workers, and successful RDAP responses are cached for a short TTL. See
[Settings > RDAP protection](toolbox.md#rdap) for the defaults.

### Errors

```json
{"error": {"code": "invalid_key", "message": "The API key is invalid, revoked or disabled."}}
```

| Status | Code | Meaning |
| --- | --- | --- |
| 400 | `invalid_request` / `invalid_json` | Bad filter, bad target or a body that is not a JSON object |
| 401 | `missing_key` | No `Authorization: Bearer` and no `X-API-Key` header |
| 401 | `invalid_key` | Unknown, rotated, disabled or deleted secret |
| 403 | `api_disabled` | The API is turned off in **API access** |
| 403 | `ip_not_allowed` | The client address is outside the key's allow-list |
| 404 | `not_found` / `unknown_tool` | Unknown endpoint, domain, DDNS id or tool |
| 405 | `method_not_allowed` | The endpoint only accepts GET |
| 413 | `payload_too_large` | JSON body above 8 KB |
| 429 | `rate_limited` | Per-key minute limit exceeded, or RDAP concurrency queue full (`Retry-After` header) |
| 500 | `internal_error` | Unexpected failure (details go to the PHP error log, never the response) |

### Request log

Every call — including rejected ones — is written to `api_request_log` with the
key, method, path, status, client address and duration. The log feeds the rate
limiter, the counters on **API access** and the recent-requests table. Rows older
than the retention setting are removed by `bin/maintenance.php` and by the
**Prune log** button.

```bash
curl -sS https://ddns.example.com/api/v1/summary -H "Authorization: Bearer $DS_API_KEY"
```

The nginx image maps `location /api/` to `api.php`, so `/api/v1/...` works as
shown. Behind another web server, route `/api/v1/*` to `public/api.php` or use
`/api.php?path=/api/v1/domains`.

## DDNS update

```http
GET /update.php?hostname=HOST&myip=IP
Authorization: Basic base64(HOST:DDNS_PASSWORD)
```

`hostname` and `myip` are required. The response body is one of:

| Body | HTTP | Notes |
| --- | --- | --- |
| `good` | 200 | Route 53 record changed |
| `nochg` | 200 | Same IP; heartbeat recorded |
| `badauth` | 401 | Hostname/password failure, disabled entry or unapproved host |
| `notfqdn` | 400 | Malformed hostname |
| `dnserror` | 502 | Invalid IP, missing AWS configuration or DNS provider failure |
| `abuse` | 429 | Rate-limited after repeated failures |

The response is `text/plain`; clients should compare the body, not the HTTP status
alone. `WWW-Authenticate` is sent for `badauth`.

The basic-auth username is accepted but not used for lookup; the `hostname`
parameter selects the entry.

## Health

```http
GET /health.php
```

Returns JSON:

```json
{
  "status": "ok",
  "app": "Domain Solutions",
  "version": "8.8.1",
  "php": "8.5.x",
  "database": "ok",
  "migrations": 9,
  "time": "2026-11-28T00:00:00+00:00"
}
```

HTTP 503 and `"status": "error"` when the database check fails. No authentication
is required and no secrets are included.

## CLI

The CLI commands are documented in [configuration.md](configuration.md):

* `bin/migrate.php`
* `bin/registrars-sync.php [--provider=ID] [--due] [--queue]`
* `bin/domain-alerts.php [--dry-run] [--test=EMAIL]`
* `bin/maintenance.php [--days=N]`
