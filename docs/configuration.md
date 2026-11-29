# Configuration

Domain Solutions reads bootstrap configuration from environment variables. Every
value can also be supplied through a Docker secret by appending `_FILE` to its
name, for example `DB_PASSWORD_FILE=/run/secrets/db_password`.

Copy `docker/.env.example` to `docker/.env` and keep the real file out of git.

## Application

| Variable | Default | Purpose |
| --- | --- | --- |
| `APP_NAME` | `Domain Solutions` | Product name in the UI and e-mails |
| `APP_URL` | empty | Public base URL used in e-mails; auto-detected when empty |
| `APP_TIMEZONE` | `UTC` | Display timezone; database timestamps are UTC |
| `APP_ENV` | `production` | Informational environment label |
| `APP_DEBUG` | `false` | Show exception details on bootstrap failures |
| `APP_SECRET` | empty | **Required to encrypt AWS/SMTP secrets** |
| `SETUP_TOKEN` | empty | Required before `setup.php` accepts an administrator |
| `DS_AUTO_MIGRATE` | `true` | Run pending migrations on every application boot |
| `SESSION_COOKIE_SECURE` | `false` | Force Secure session cookies |
| `SESSION_IDLE_TIMEOUT` | `7200` | Session idle timeout in seconds |
| `TRUSTED_PROXIES` | empty | Comma-separated proxy IPs allowed to send forwarded headers |
| `LOG_RETENTION_DAYS` | `30` | Default DDNS log retention for maintenance |

Generate `APP_SECRET` once with `openssl rand -hex 32`. Changing it makes
previously encrypted secrets unreadable; re-enter the AWS and SMTP secrets after a
rotation.

## Database

| Variable | Purpose |
| --- | --- |
| `DB_SERVER` | MySQL/MariaDB host |
| `DB_NAME` | Database name |
| `DB_USERNAME` | Database user |
| `DB_PASSWORD` | Database password |

The user needs DDL rights for migrations (`CREATE`, `ALTER`, `INDEX`) plus normal
DML rights. Tables and indexes use `utf8mb4`.

## SSO

| Variable | Purpose |
| --- | --- |
| `KEYCLOAK_BASE_URL` | Keycloak base URL, without `/realms/...` |
| `KEYCLOAK_REALM` | Realm name |
| `KEYCLOAK_CLIENT_ID` | Confidential OIDC client ID |
| `KEYCLOAK_CLIENT_SECRET` | OIDC client secret |
| `KEYCLOAK_REDIRECT_URI` | Public `index.php` URL registered in Keycloak |
| `RESTRICT_USERS` | Optional SSO allow-list |

`RESTRICT_USERS` accepts e-mails, exact domains, `@example.com`, `*@example.com`
and `*`. Matching is case-insensitive and exact; `example.com` does not match
`mail.example.com`.

## Registrar providers

| Variables | Provider |
| --- | --- |
| `ENOM_UID`, `ENOM_PW`, `ENOM_API_URL` | ENOM |
| `OPENSRS_USERNAME`, `OPENSRS_API_KEY`, `OPENSRS_API_URL` | OpenSRS |
| `OPENPROVIDER_USERNAME`, `OPENPROVIDER_PASSWORD`, `OPENPROVIDER_API_URL` | OpenProvider |
| `DOMAIN101_API_TOKEN`, `DOMAIN101_API_URL` | 101Domain (beta) |
| `REGISTRAR_TIMEOUT` | HTTP timeout for provider calls |

A provider is configured only when its credential pair/token is non-empty.

## Alerts and SMTP

The following environment values seed the settings table on first migration:

| Variable | Default |
| --- | --- |
| `ALERTS_ENABLED` | `false` |
| `ALERT_TO` | empty |
| `ALERT_DOMAIN_DAYS` | `30,14,7,3,1` |
| `ALERT_DDNS_SILENT_HOURS` | `48` |
| `ALERT_REPEAT_HOURS` | `24` |
| `ALERT_EXPIRED_REPEAT_DAYS` | `7` |
| `SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION` | empty, `587`, `tls` |
| `SMTP_USERNAME`, `SMTP_PASSWORD` | empty |
| `SMTP_FROM_EMAIL`, `SMTP_FROM_NAME` | empty, `Domain Solutions` |

After the first run, use **Settings** in the UI to change alert rules and SMTP.
The SMTP password is encrypted with `APP_SECRET` and never rendered back.

## Runtime settings

These are stored in the `settings` table and editable in the UI:

* default locale and theme
* alert enablement, recipients, thresholds and repeat intervals
* SMTP host, port, encryption, credentials, sender

Registrar credentials remain environment-only.

## Reverse proxy

Set `TRUSTED_PROXIES` to the proxy addresses that may supply
`X-Forwarded-For`/`X-Forwarded-Proto`. Set `APP_URL` to the public HTTPS URL and
`SESSION_COOKIE_SECURE=true`. The image serves port 80 internally; terminate TLS
at the proxy.

## Health

`GET /health.php` returns JSON with application version, PHP version, database
status and applied migration count. It returns HTTP 503 when the database check
fails. It does not expose secrets.

## Scheduled commands

```cron
*/15 * * * * docker exec domainsolutions php /var/www/html/bin/registrars-sync.php
*/15 * * * * docker exec domainsolutions php /var/www/html/bin/domain-alerts.php
15 3 * * *   docker exec domainsolutions php /var/www/html/bin/maintenance.php
```

`maintenance.php` removes old DDNS logs, stale auth failures, old alert history,
resolved alert state and absent registrar domains. It never runs on web requests.
