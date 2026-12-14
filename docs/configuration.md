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
| `TRUSTED_PROXIES` | empty | Comma-separated proxy IPs or CIDR ranges allowed to send forwarded headers |
| `TRUSTED_PROXY_HOPS` | `0` | Trust the last N proxy hops when `TRUSTED_PROXIES` is empty |
| `LOG_RETENTION_DAYS` | `30` | Default DDNS log retention for maintenance |

Generate `APP_SECRET` once with `openssl rand -hex 32`. Changing it makes
previously encrypted secrets unreadable; re-enter the AWS and SMTP secrets after a
rotation.

## Container networking

| Variable | Default | Purpose |
| --- | --- | --- |
| `HTTP_PORT` | `80` | nginx listen port inside the container; with host networking this is the host port itself |
| `HOST_PORT` | `5666` | published host port in the default bridge-mode `docker-compose.yml` |

`HTTP_PORT` is validated at container startup and must be an integer between 1
and 65535. The default Compose file enables IPv6 on its network so outbound
IPv6 probes work when the Docker host has IPv6 connectivity. See
[Setup](setup.md#ports-ipv6-and-host-networking) for the host-network alternative
and its database addressing notes.

## Database

| Variable | Purpose |
| --- | --- |
| `DB_SERVER` | MySQL/MariaDB host |
| `DB_NAME` | Database name |
| `DB_USERNAME` | Database user |
| `DB_PASSWORD` | Database password |

The user needs DDL rights for migrations (`CREATE`, `ALTER`, `INDEX`) plus normal
DML rights. Tables and indexes use `utf8mb4`.

## Authentication

| Variable | Default | Purpose |
| --- | --- | --- |
| `AUTH_METHOD` | `account` | `none`, `account` or `keycloak` |
| `ACCOUNT_LOGIN` | empty | E-mail address used by `AUTH_METHOD=account` |
| `ACCOUNT_PASSWORD` | empty | Password used by `AUTH_METHOD=account`, 12+ characters |
| `RECAPTCHA_CLIENTID` | empty | Google reCAPTCHA v3 site key (optional) |
| `RECAPTCHA_CLIENTSECRET` | empty | Google reCAPTCHA v3 secret key (optional) |

`AUTH_METHOD` decides which control the login page renders and nothing else:

| Value | Login page | Who gets in |
| --- | --- | --- |
| `none` | no form; `/index.php` redirects to the dashboard | everyone who can reach the port |
| `account` | e-mail + password form | the single `ACCOUNT_LOGIN`/`ACCOUNT_PASSWORD` pair |
| `keycloak` | SSO button | Keycloak accounts that exist in the users table |

The block is validated during bootstrap. An unusable configuration stops the
application with a 503 page that lists every problem (CLI scripts write the same
message to `STDERR` and exit `1`), regardless of `APP_DEBUG`. Rules:

* `AUTH_METHOD` must be one of the three values above.
* `account` requires a valid e-mail `ACCOUNT_LOGIN` and an `ACCOUNT_PASSWORD` of
  at least 12 characters that differs from the login and is not a published
  default (`admin123`, `changeme`, `password`, ...).
* `RECAPTCHA_CLIENTID` and `RECAPTCHA_CLIENTSECRET` must be set together, or both
  left empty.
* `keycloak` requires every `KEYCLOAK_*` value listed below.

`AUTH_METHOD=none` removes authentication completely. Use it only when the port is
reachable exclusively through a trusted network or an authenticating reverse
proxy; a warning is written to the PHP error log on every request.

Credentials for `account` mode live in the environment, not in the database: no
users row is created, no password hash is stored and `last_login_at` is not
updated. A session is tied to the method it was created with, so switching
`AUTH_METHOD` signs everyone out once.

With both reCAPTCHA keys set, the account form verifies each attempt server-side
(reCAPTCHA v3, score threshold `0.5`) before comparing credentials, and the
`Content-Security-Policy` allows the Google hosts the script needs.

## Keycloak SSO

| Variable | Purpose |
| --- | --- |
| `KEYCLOAK_BASE_URL` | Keycloak base URL, without `/realms/...` |
| `KEYCLOAK_REALM` | Realm name |
| `KEYCLOAK_CLIENT_ID` | Confidential OIDC client ID |
| `KEYCLOAK_CLIENT_SECRET` | OIDC client secret |
| `KEYCLOAK_REDIRECT_URI` | Callback URL; defaults to `<APP_URL>/index.php` |
| `KEYCLOAK_ACCOUNTS` | Optional SSO allow-list |

`KEYCLOAK_ACCOUNTS` accepts e-mails, exact domains, `@example.com`, `*@example.com`
and `*`. Matching is case-insensitive and exact; `example.com` does not match
`mail.example.com`. An empty value allows any account that exists in the users
table. `RESTRICT_USERS` is the deprecated former name and is still read when
`KEYCLOAK_ACCOUNTS` is empty.

## Registrar providers

| Variables | Provider |
| --- | --- |
| `ENOM_UID`, `ENOM_API_TOKEN`, `ENOM_PW`, `ENOM_API_URL` | ENOM |
| `OPENSRS_USERNAME`, `OPENSRS_API_KEY`, `OPENSRS_API_URL` | OpenSRS |
| `OPENPROVIDER_USERNAME`, `OPENPROVIDER_PASSWORD`, `OPENPROVIDER_API_URL` | OpenProvider |
| `DOMAIN101_API_TOKEN`, `DOMAIN101_API_URL` | 101Domain (beta) |
| `AWS_REGISTRAR_ACCESS_KEY_ID`, `AWS_REGISTRAR_SECRET_ACCESS_KEY`, `AWS_REGISTRAR_SESSION_TOKEN` | AWS Route 53 Domains (explicit credentials) |
| `AWS_REGISTRAR_USE_DDNS_CREDENTIALS`, `AWS_REGISTRAR_USE_DEFAULT_CREDENTIALS` | AWS Route 53 Domains (stored Route 53 credentials or SDK default chain) |
| `REGISTRAR_TIMEOUT` | HTTP timeout for provider calls |

A provider is configured only when its credential pair/token is non-empty. AWS
Route 53 Domains is also configured by its stored-credentials or SDK-default-chain
flags.

ENOM authenticates with `uid` + `pw`, where an API token **replaces the
password**: set `ENOM_API_TOKEN` (created at <https://cp.enom.com/apitokens/>)
and keep `ENOM_UID` as the account login ID. `ENOM_PW` is a legacy fallback for
password-only accounts and is ignored when `ENOM_API_TOKEN` is set. Both values
are trimmed before the request.
`php bin/enom-probe.php` checks `CheckLogin`, one `GetDomains` page and the
adapter count; see [registrars.md](registrars.md#enom-troubleshooting).

`OPENPROVIDER_USERNAME`/`OPENPROVIDER_PASSWORD` must belong to an **API user**
(Tools > API users), not the panel login. `php bin/openprovider-probe.php` checks
the login, `GET /v1/domains?limit=1&offset=0` and the adapter count; see
[registrars.md](registrars.md#openprovider-troubleshooting).

`OPENSRS_API_URL` defaults to the live RWI host
`https://rr-n1-tor.opensrs.net:55443`; whitelist the server IP in the OpenSRS
panel. Set it to `https://horizon.opensrs.net:55443` to use the test environment.
Test and live profiles each have their own API key. `php bin/opensrs-probe.php`
prints the signed request and the raw reply to debug authentication failures; see
[registrars.md](registrars.md#opensrs-troubleshooting).

**AWS Route 53 Domains** reads the registrar service, not Route 53 DNS hosted
zones. The IAM principal needs `route53domains:ListDomains`; the client always
signs for `us-east-1`, because Route 53 Domains is a global service. Choose one
credential source:

1. `AWS_REGISTRAR_ACCESS_KEY_ID` + `AWS_REGISTRAR_SECRET_ACCESS_KEY` (and
   optionally `AWS_REGISTRAR_SESSION_TOKEN`) for a dedicated key;
2. `AWS_REGISTRAR_USE_DDNS_CREDENTIALS=true` to reuse the AWS credentials stored
   on the **AWS credentials** page (requires `APP_SECRET` to decrypt the secret);
3. `AWS_REGISTRAR_USE_DEFAULT_CREDENTIALS=true` to use the AWS SDK default chain
   (environment, shared config, ECS task role or EC2 instance role).

`ListDomains` returns only the domain name, expiry, auto-renew and transfer lock;
nameservers and provider status text are not available, so they are shown as
`—` and the normalized status is derived from the expiry date. See
[registrars.md](registrars.md#where-to-get-each-credential) for the credential
steps and the validated registrar-only, DDNS-only and combined IAM policies.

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
* automatic registrar sync enablement and interval
* delay between Registro.br RDAP lookups
* RDAP protection: max concurrency (default 2), queue wait (500 ms), cache TTL
  (300 s) and request timeout (8 s)
* SMTP host, port, encryption, credentials, sender

Registrar credentials remain environment-only.

## RDAP concurrency and PHP-FPM

The application limits concurrent external RDAP requests across all PHP-FPM
workers with file-lock slots under `var/http/gate`. A request waits at most the
configured queue time (500 ms by default) for a slot; if none is free it returns
`rate_limited` (HTTP 429 with `Retry-After` over the API) so a burst from an
automation client cannot occupy the whole worker pool. Successful and redirect
responses are cached per RDAP URL under `var/http/cache`, and identical cache
misses are single-flighted. RDAP requests use a short timeout (8 s) and do not
sleep through retry backoffs.

The Docker image also overrides the upstream PHP-FPM pool default of 5 workers:
`zzz-app.conf` sets `pm.max_children = 20`, `pm.max_requests = 500`,
`pm.start_servers = 3`, `pm.min_spare_servers = 2` and `pm.max_spare_servers = 6`.
For a custom deployment or a separate pool (for example a pool named `dns`), set
at least `pm.max_children = 20` and `pm.max_requests = 500` there as well, while
keeping a few workers free for the UI, health probe and API. The `var/` directory
must be writable by the PHP-FPM user.

## Reverse proxy

Choose one way to tell the application which proxies it may trust:

```env
# Precise: trust these proxy addresses or networks.
TRUSTED_PROXIES=172.18.0.1
# or: TRUSTED_PROXIES=172.18.0.0/16

# Simpler when the proxy address is not fixed: trust the last N hops.
TRUSTED_PROXY_HOPS=1
```

`TRUSTED_PROXY_HOPS=1` is the usual setting for a single reverse proxy; add one
for each extra proxy in the chain. `TRUSTED_PROXIES` takes precedence when both
are set. Hop trust cannot verify the peer address, so use it only when the
application port is not directly reachable — otherwise a client could forge
`X-Forwarded-For` and bypass IP allow-lists.

In both modes the forwarding headers are ignored unless trust is configured, and
`X-Forwarded-For` is read from right to left so trusted hops are skipped and a
client-supplied value cannot spoof its address. The resolved address is used by
the API key allow-list, login and DDNS rate limits, and the request log.

Set `APP_URL` to the public HTTPS URL and `SESSION_COOKIE_SECURE=true`. The image
serves port 80 internally by default (`HTTP_PORT` overrides it); terminate TLS at
the proxy.

## Health

`GET /health.php` returns JSON with application version, PHP version, database
status and applied migration count. It returns HTTP 503 when the database check
fails. It does not expose secrets.

## Scheduled commands

```cron
*/15 * * * * docker exec domainsolutions php /var/www/html/bin/registrars-sync.php --due
*/15 * * * * docker exec domainsolutions php /var/www/html/bin/domain-alerts.php
15 3 * * *   docker exec domainsolutions php /var/www/html/bin/maintenance.php
```

Use `--due` for the registrar job: it consults **Settings > Automatic registrar
sync** and only syncs providers whose last success is older than the configured
interval. Without `--due`, the command forces a sync. `--queue` drains jobs left
in the background-sync queue, for example after the container was recreated in
the middle of a web-triggered sync.

`maintenance.php` removes old DDNS logs, stale auth failures, old alert history,
resolved alert state and absent registrar domains. It never runs on web requests.
