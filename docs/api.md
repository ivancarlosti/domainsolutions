# HTTP API

The public surface is intentionally small: the DDNS update endpoint and a health
probe. All other pages are session-authenticated HTML.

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
  "version": "8.0.0",
  "php": "8.5.x",
  "database": "ok",
  "migrations": 8,
  "time": "2026-11-28T00:00:00+00:00"
}
```

HTTP 503 and `"status": "error"` when the database check fails. No authentication
is required and no secrets are included.

## CLI

The CLI commands are documented in [configuration.md](configuration.md):

* `bin/migrate.php`
* `bin/registrars-sync.php [--provider=ID]`
* `bin/domain-alerts.php [--dry-run] [--test=EMAIL]`
* `bin/maintenance.php [--days=N]`
