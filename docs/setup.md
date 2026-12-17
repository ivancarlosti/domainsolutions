# Setup and sign-in

## Requirements

* Docker Compose
* MySQL 8 / MariaDB 12.3
* An HTTPS reverse proxy for production
* Optional Keycloak realm/client for SSO
* Optional AWS Route 53 hosted zone

## First installation

1. Create `docker/.env` from `docker/.env.example`.
2. Choose `AUTH_METHOD`:
   * `account` (default) - set `ACCOUNT_LOGIN` and `ACCOUNT_PASSWORD` (12+ chars,
     different from the login). This is the only required credential source.
   * `keycloak` - set every `KEYCLOAK_*` value listed in
     [Configuration](configuration.md).
   * `none` - only behind a trusted network or an authenticating proxy.
3. Set `APP_SECRET`, `SETUP_TOKEN`, database variables and the public `APP_URL`.
4. Start the stack:
   ```bash
   docker compose pull && docker compose up -d
   ```
5. Sign in at `/index.php`.

Migrations run automatically when the application boots. The application refuses
to start while the authentication block is invalid and lists the offending
variables on a 503 page.

`AUTH_METHOD=keycloak` additionally needs at least one account in the users table:

```text
https://your-host/setup.php?token=YOUR_SETUP_TOKEN
```

Enter the e-mail address of an existing Keycloak account. Setup is disabled once an
account exists and refuses to run when `SETUP_TOKEN` is empty.

## Sign-in methods

The login page renders exactly one method, selected by `AUTH_METHOD`:

| `AUTH_METHOD` | Login page | Accounts |
| --- | --- | --- |
| `account` | e-mail + password form | one environment pair, no database row |
| `keycloak` | "Sign in with SSO" button | rows in the users table |
| `none` | none, `/index.php` redirects to the dashboard | not required |

`account` mode compares the submitted values with `ACCOUNT_LOGIN` and
`ACCOUNT_PASSWORD`; nothing is hashed, stored or written back. Optionally set both
`RECAPTCHA_CLIENTID` and `RECAPTCHA_CLIENTSECRET` to require a Google reCAPTCHA v3
check before the credentials are compared.

SSO uses the authorization-code flow with a per-login `state` value and a signed
session. The Keycloak client must allow the configured redirect URI and the same
URI as a post-logout redirect. `KEYCLOAK_REDIRECT_URI` defaults to
`<APP_URL>/index.php`.

`KEYCLOAK_ACCOUNTS` is an additional allow-list for SSO accounts. When it is set,
an SSO address outside the list is denied even if the local user exists.
`RESTRICT_USERS` is the deprecated alias and is still read when
`KEYCLOAK_ACCOUNTS` is empty.

Sessions remember which method signed them in. Changing `AUTH_METHOD` (or
upgrading from a release without this switch) signs existing sessions out once and
shows "The sign-in method changed. Please sign in again."

## Adding users

With `AUTH_METHOD=keycloak`, **Users** records e-mail addresses that may complete
SSO sign-in. Addresses are stored without a password; the password lives in
Keycloak.

With `AUTH_METHOD=account` or `none` the users list is informational: the sign-in
credentials come from `ACCOUNT_LOGIN`/`ACCOUNT_PASSWORD`, not from a row in this
table.

A user cannot delete their own account, and the last account cannot be deleted.

## Ports, IPv6 and host networking

The default `docker-compose.yml` uses a bridge network with IPv6 enabled
(`enable_ipv6: true`), so the container receives an IPv6 address and can make
outbound IPv6 connections when the Docker host has IPv6 connectivity. Docker
must have IPv6 forwarding and `ip6tables` enabled on the host (the default on
current Docker releases); verify the container path with a Toolbox `nc` probe
using `family: ipv6` against an IPv6-capable host.

Container port options:

| Variable | Default | Purpose |
| --- | --- | --- |
| `HTTP_PORT` | `80` | nginx listen port inside the container |
| `HOST_PORT` | `5666` | published host port in `docker-compose.yml` |

For example, `HOST_PORT=8080` publishes the default container port `80` on host
port `8080`.

When port `80` is already occupied or the container must share the host's
network stack directly, use `docker/docker-compose.host.yml` instead of the
default Compose file. It runs with `network_mode: host`, so there is no port
mapping and nginx binds `HTTP_PORT` directly on the host (default `5666`, so the
default external port stays the same):

```bash
docker compose -f docker-compose.host.yml up -d
```

Set `HTTP_PORT` in `.env` to choose another host port in this mode. Host
networking is Linux-only and shares the host loopback and interfaces; use a
firewall or bind the reverse proxy appropriately. With a database on the same
host, set `DB_SERVER=127.0.0.1` (or the host's LAN address) because
`host.docker.internal` points at the Docker bridge gateway rather than loopback.

## Reverse proxy

Terminate TLS at nginx/Traefik/Caddy and forward to port `5666` (or the port you
chose). Set:

```env
APP_URL=https://domains.example.com
SESSION_COOKIE_SECURE=true
# Either list the proxy address or network:
TRUSTED_PROXIES=172.18.0.1
# ...or trust the last hop when the proxy address is not fixed:
# TRUSTED_PROXY_HOPS=1
```

Only trust proxies you control. `TRUSTED_PROXIES` accepts plain IPs or CIDR
ranges (for example `172.18.0.0/16` for a Docker network). `TRUSTED_PROXY_HOPS=1`
is enough for a single proxy and needs no address; add one per extra proxy. Hop
trust must only be used when the application port is firewalled or otherwise not
directly reachable. API key allow-lists then evaluate the real client from
`X-Forwarded-For` instead of the proxy address.

## Upgrades

1. Back up the database.
2. Deploy the new image.
3. Keep `APP_SECRET` stable so encrypted secrets remain readable.
4. Start the container; migrations apply automatically.

Migration `002_ddns_security` hashes existing plaintext DDNS passwords and clears
the legacy column. Existing DDNS clients continue to send the same password.

## Troubleshooting

* **Application unavailable** - check `DB_*`, database health and the PHP error
  log. `APP_DEBUG=true` shows the bootstrap exception.
* **Authentication configuration is invalid** - the 503 page names the offending
  variable (`ACCOUNT_PASSWORD` too short, `RECAPTCHA_*` half configured, missing
  `KEYCLOAK_*`). Fix `.env` and restart.
* **Setup locked** - `SETUP_TOKEN` is missing, or an administrator already exists.
* **SSO denied** - check `KEYCLOAK_ACCOUNTS`, the local user record, and the
  Keycloak redirect URI.
* **No registrar domains** - verify environment credentials and run a sync from
  **Registrars** or `bin/registrars-sync.php`. Registro.br domains are added manually
  on the same page with their RDAP entity handle.
* **Alerts not delivered** - configure SMTP in **Settings** and use the test
  e-mail form before enabling alerts.
