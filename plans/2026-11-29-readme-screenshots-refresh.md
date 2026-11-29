# README Screenshots Refresh

- **Date:** 2026-11-29
- **Status:** Completed
- **Scope:** `docs/screenshots/`, `README.md`

## Context

The Domain Solutions 8.0.0 rewrite replaced the DDNS-only interface with a
multi-module console (dashboard, DDNS, AWS credentials, registrars, alerts,
users, logs and settings). The previous screenshots were removed in `156a911`
together with the old UI, so `README.md` currently has no visual overview of the
application.

The old capture plan (`plans/2026-10-23-readme-screenshots.md`) is kept as
history. It documents viewport-sized Chrome CLI captures and a temporary session
helper. This refresh uses full-page Playwright captures and a real form login
instead, which avoids hand-tuned window heights.

## Goal

Add ten light-theme screenshots covering every module plus the two unauthenticated
flows, keep them in `docs/screenshots/`, and embed them in `README.md` above the
managed buttons/footer blocks.

Only dummy data is used: RFC 5737 documentation IP ranges, `example.com`
hostnames, and AWS' published example access key. No real credentials, FQDNs or
customer data appear in the images.

## Inventory

Viewport width is 1440 px; each capture is full-page at `deviceScaleFactor: 1`.

| File | Page | Route | Notes |
| --- | --- | --- | --- |
| `docs/screenshots/01-login.png` | Login (local + Keycloak SSO) | `/index.php` | Logged-out context, local form enabled |
| `docs/screenshots/02-setup-wizard.png` | Setup wizard | `/setup.php?token=…` | Captured while the `users` table is empty |
| `docs/screenshots/03-dashboard.png` | Dashboard | `/dashboard.php` | Stats, cURL example, registrar cards; no warning banners |
| `docs/screenshots/04-manage-ddns.png` | DDNS entries | `/manage_ddns.php` | Enabled, disabled and silent entries; add form |
| `docs/screenshots/05-manage-aws.png` | AWS credentials | `/manage_aws.php` | One demo credential, approved FQDNs |
| `docs/screenshots/06-registrars.png` | Registrar domain pool | `/registrars.php` | Four configured providers, sync state, mixed statuses |
| `docs/screenshots/07-alerts.png` | Alerts | `/alerts.php` | Two active issues plus delivery history |
| `docs/screenshots/08-manage-users.png` | Users | `/manage_users.php` | Password and SSO-only users |
| `docs/screenshots/09-view-logs.png` | DDNS logs | `/view_logs.php` | Enough rows to render pagination |
| `docs/screenshots/10-settings.png` | Settings | `/settings.php` | en-US, light theme, alerts + dummy SMTP configured |

## Steps

1. Build the runtime image from the repository root:

   ```bash
   docker build -t domainsolutions:docs-shots .
   ```

   Fallback if the build cannot fetch Composer packages: run the existing
   `domainsolutions-test-app:latest` image with the repository bind-mounted at
   `/var/www/html`, mirroring `docker/docker-compose.test.yml`.

2. Start a throwaway database and application on an isolated network:

   ```bash
   docker network create domainsolutions-docs-net
   docker run -d --name domainsolutions-docs-db --network domainsolutions-docs-net \
     -e MARIADB_ROOT_PASSWORD=rootpw -e MARIADB_DATABASE=dns \
     -e MARIADB_USER=dns -e MARIADB_PASSWORD=dnspw mariadb:11.4

   docker run -d --name domainsolutions-docs-app --network domainsolutions-docs-net \
     -p 127.0.0.1:5667:80 \
     -e DB_SERVER=domainsolutions-docs-db -e DB_NAME=dns \
     -e DB_USERNAME=dns -e DB_PASSWORD=dnspw \
     -e APP_SECRET=docs-demo-secret-not-for-production \
     -e SETUP_TOKEN=docs-demo-setup-token \
     -e APP_URL=http://domains.example.com:5667 \
     -e SESSION_COOKIE_SECURE=false -e DS_AUTO_MIGRATE=true \
     -e TRUSTED_PROXIES=172.27.0.1 \
     -e KEYCLOAK_BASE_URL=https://sso.example.com \
     -e KEYCLOAK_REALM=domainsolutions-demo \
     -e KEYCLOAK_CLIENT_ID=domainsolutions \
     -e KEYCLOAK_CLIENT_SECRET=demo-secret \
     -e KEYCLOAK_REDIRECT_URI=http://domains.example.com:5667/index.php \
     -e ALERTS_ENABLED=true -e ALERT_TO=ops@example.com \
     -e SMTP_HOST=smtp.example.com -e SMTP_FROM_EMAIL=alerts@example.com \
     -e ENOM_UID=demo -e ENOM_PW=demo \
     -e ENOM_API_URL=https://reseller.enom.com/interface.asp \
     -e OPENSRS_USERNAME=demo -e OPENSRS_API_KEY=demo \
     -e OPENPROVIDER_USERNAME=demo -e OPENPROVIDER_PASSWORD=demo \
     -e DOMAIN101_API_TOKEN=demo \
     domainsolutions:docs-shots
   ```

   Wait for `http://127.0.0.1:5667/health.php` to return `"status":"ok"`.

3. Capture `02-setup-wizard.png` before any user exists, then seed the demo data
   with a temporary PHP script copied into the container (never into the repo):

   - users: `admin@example.com` (password login), `jane.doe@example.com`,
     `ops@example.com` and `sam@example.com` (SSO only);
   - AWS: AWS' published example key pair, zone `Z0123456789ABCDEFGHIJ`;
   - DDNS: IPv4, IPv6/AAAA, disabled and silent entries;
   - logs: ~28 rows so pagination renders;
   - registrar domains: ~14 across all four providers with mixed statuses and
     expiries;
   - sync state: successful runs for each provider;
   - alerts: two active issues and three history rows;
   - settings: `default_locale=en-US`, `default_theme=light`, alerts enabled,
     dummy SMTP host/from and an encrypted dummy SMTP password.

4. Capture the authenticated pages with Playwright, using the installed Google
   Chrome and a host-resolver mapping so the dashboard cURL block shows
   `domains.example.com:5667` instead of `127.0.0.1`. Send
   `X-Forwarded-For: 203.0.113.24` so the DDNS form shows a documentation
   address instead of the Docker gateway:

   ```bash
   node /tmp/ds-shots/capture-setup.js   # before seeding, setup.php only
   node /tmp/ds-shots/capture-pages.js   # after login, remaining nine pages
   ```

   Log in through the real form, then capture each page with
   `fullPage: true`, `--hide-scrollbars` and a 1440×900 viewport.

5. Copy the PNGs into `docs/screenshots/`, inspect each image, verify dimensions
   and non-zero sizes, then add a `## Screenshots` section to `README.md` after
   the buttons block and before `## Modules`. Five two-column tables keep the
   README compact.

6. Validate that every README image path exists, tear down the containers and
   network, and remove the temporary capture directory.

## Risks

- **Build needs network access.** Composer install runs inside the image; fall
  back to the cached test image with a bind mount if the registry or Packagist
  is unreachable.
- **Screenshot dates age.** Timestamps are relative to the capture date; re-run
  steps 1–6 to refresh. Keep file names stable because `README.md` links to them.
- **Demo credentials in the image.** Registrar and SMTP values are dummy
  `example.com` values supplied only to the throwaway container; nothing real is
  committed.
- **Release ZIP size.** `build.yml` intentionally keeps `docs/` and `plans/` in
  the backup ZIP, so the PNGs add roughly 2–4 MB. This is acceptable for a backup
  artifact.
- **CSP forbids inline styles.** The capture script must not inject CSS; use the
  browser flags and the application's own styles instead.
