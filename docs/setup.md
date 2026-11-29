# Setup and sign-in

## Requirements

* Docker Compose
* MySQL 8 / MariaDB 11
* An HTTPS reverse proxy for production
* Optional Keycloak realm/client for SSO
* Optional AWS Route 53 hosted zone

## First installation

1. Create `docker/.env` from `docker/.env.example`.
2. Set `APP_SECRET`, `SETUP_TOKEN`, database variables and the public `APP_URL`.
3. Start the stack:
   ```bash
   docker compose pull && docker compose up -d
   ```
4. Open:
   ```text
   https://your-host/setup.php?token=YOUR_SETUP_TOKEN
   ```
5. Create the first administrator with a password of at least 12 characters.
6. Sign in at `/index.php`.

Migrations run automatically when the application boots. The setup page refuses
to create an account when `SETUP_TOKEN` is empty or when a user already exists.

## Sign-in methods

* **Keycloak SSO** - shown when `KEYCLOAK_BASE_URL`, `KEYCLOAK_REALM`,
  `KEYCLOAK_CLIENT_ID` and `KEYCLOAK_REDIRECT_URI` are set.
* **Local password** - shown when at least one user has a password hash.

SSO uses the authorization-code flow with a per-login `state` value and a signed
session. The Keycloak client must allow the configured redirect URI and the same
URI as a post-logout redirect.

`RESTRICT_USERS` is an additional allow-list for SSO accounts. When it is set,
an SSO address outside the list is denied even if the local user exists. Local
password sign-in is unaffected.

## Adding users

**Users** can add an e-mail address:

* with a local password (12+ characters), or
* without a password for SSO-only access.

A user cannot delete their own account, and the last account cannot be deleted.

## Reverse proxy

Terminate TLS at nginx/Traefik/Caddy and forward to port `5666` (or the port you
chose). Set:

```env
APP_URL=https://domains.example.com
SESSION_COOKIE_SECURE=true
TRUSTED_PROXIES=172.18.0.1
```

Only list proxies you control. They are allowed to supply forwarded headers.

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
* **Setup locked** - `SETUP_TOKEN` is missing, or an administrator already exists.
* **SSO denied** - check `RESTRICT_USERS`, the local user record, and the
  Keycloak redirect URI.
* **No registrar domains** - verify environment credentials and run a sync from
  **Registrars** or `bin/registrars-sync.php`.
* **Alerts not delivered** - configure SMTP in **Settings** and use the test
  e-mail form before enabling alerts.
