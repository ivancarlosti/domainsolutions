# Security

## Secrets

* `APP_SECRET` encrypts the AWS secret access key and SMTP password.
* Encryption uses `sodium_crypto_secretbox` with a random nonce and a SHA-256
  derived key.
* Stored values use the `enc:v1:` prefix. Legacy plaintext AWS secrets are still
  readable once and are re-encrypted on save.
* If `APP_SECRET` is missing, saving secrets is refused. Existing encrypted
  secrets cannot be read until the same key is restored.
* The UI masks secrets; they are never rendered back into HTML.

Use Docker secrets and the `_FILE` variables for production:

```yaml
secrets:
  app_secret:
    file: ./app_secret.txt
services:
  domainsolutions:
    environment:
      APP_SECRET_FILE: /run/secrets/app_secret
    secrets: [app_secret]
```

## Authentication and sessions

* Local passwords use `password_hash` (bcrypt).
* Keycloak SSO uses the authorization-code flow, a per-login `state` value and
  server-side token exchange.
* Sessions are named `DS_SESSION`, HttpOnly, SameSite=Lax and Secure when
  `SESSION_COOKIE_SECURE=true` or HTTPS is detected.
* Idle sessions expire after `SESSION_IDLE_TIMEOUT`.
* Logout is POST-only and protected by CSRF.
* SSO-only accounts have a `NULL` password hash and cannot use local login.

## CSRF

Every state-changing form includes a session-bound token. Invalid tokens return
HTTP 400. This includes DDNS entry changes, user management, AWS settings, alert
runs, SMTP tests, sync actions and logout.

## DDNS protection

* DDNS passwords are hashed.
* Unknown hostnames and wrong passwords both return `badauth`.
* Failed attempts are limited per IP; excess attempts return HTTP 429 `abuse`.
* `hostname` must match an approved exact/wildcard FQDN.
* Only the required Route 53 zone is used.
* Provider errors are generic to the client and detailed only in logs.

## Setup

`setup.php` is inert unless:

* the `users` table is empty, and
* `SETUP_TOKEN` is set, and
* the supplied token matches.

After the first account, setup only displays a locked state.

## HTTP headers

The application sends:

* `Content-Security-Policy` with `default-src 'self'`, frame denial and no
  object/plugin sources
* `X-Content-Type-Options: nosniff`
* `X-Frame-Options: DENY`
* `Referrer-Policy: strict-origin-when-cross-origin`
* `Permissions-Policy` disabling camera/microphone/geolocation
* `Strict-Transport-Security` over HTTPS
* `Cross-Origin-Opener-Policy: same-origin`

There are no inline scripts. `app.js` is served from the application origin.

## Reverse proxy

* Terminate TLS at a trusted proxy.
* Set `APP_URL` to the public HTTPS URL.
* Set `SESSION_COOKIE_SECURE=true`.
* Set `TRUSTED_PROXIES` only to addresses you control.
* Do not expose MySQL or the container's internal port directly.
* Keep `APP_DEBUG=false` in production.

## Operational checklist

- [ ] Random `APP_SECRET` stored as a secret
- [ ] Random `SETUP_TOKEN`, removed or rotated after setup
- [ ] HTTPS with HSTS
- [ ] Database not publicly reachable
- [ ] Least-privilege Route 53 IAM policy
- [ ] Registrar credentials scoped to the reseller account
- [ ] SMTP uses TLS
- [ ] Backups of the database and encryption key
- [ ] Alerts and maintenance cron jobs configured
- [ ] Dependabot and CodeQL alerts reviewed

Report vulnerabilities through the repository security advisory page.
