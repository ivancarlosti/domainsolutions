# AUTH_METHOD login modes (`none` | `account` | `keycloak`)

- **Date:** 2026-11-29
- **Status:** Implemented
- **Scope:** `dbconfig.php`, `src/Auth/AuthConfig.php`, `src/Auth/AuthConfigException.php`,
  `src/Auth/Recaptcha.php`, `src/Auth/Session.php`, `src/Security/Security.php`,
  `src/View/View.php`, `public/bootstrap.php`, `public/index.php`, `public/auth.php`,
  `public/setup.php`, `public/manage_users.php`, `public/sso.php`, `bin/bootstrap.php`,
  `docker/.env.example`, `docker/docker-compose.test.yml`, `locales/*.json`,
  `tests/auth_test.php`, `tests/run.php`, `tests/sso_helpers_test.php`,
  `README.md`, `docs/configuration.md`, `docs/setup.md`, `docs/security.md`,
  `docs/testing.md`

## Context

The login page always rendered every method it could find: a Keycloak button when
`KEYCLOAK_*` was set plus a local password form when any row in `users` had a
`password_hash`. Operators who wanted a single e-mail/password pair had to create
a database user with a hashed password, and there was no way to run the
application without authentication at all (for example behind an authenticating
proxy).

The `sync` project solved the same problem with an `AUTH_METHOD` switch. Domain
Solutions should behave the same way: one variable selects the method, and the
login page renders only the matching control.

## Goal

1. Add `AUTH_METHOD` with three values:
   - `none` — no sign-in; `/index.php` redirects to the dashboard and every
     request logs a warning.
   - `account` — one `ACCOUNT_LOGIN`/`ACCOUNT_PASSWORD` pair from the
     environment, compared with `hash_equals`; no database row, no hash, no
     `last_login_at`.
   - `keycloak` — the existing OpenID Connect flow, where the `users` table is
     the registry of accounts allowed to sign in.
2. Refuse to start with an invalid block instead of failing at sign-in time.
3. Keep the login page, setup page and users page consistent with the selected
   method, including a mode banner and no password input anywhere.
4. Keep `RESTRICT_USERS` working as a deprecated alias of the new
   `KEYCLOAK_ACCOUNTS` allow-list.
5. Optional Google reCAPTCHA v3 on the account form.

## Steps

1. **`dbconfig.php`** — new constants `AUTH_METHOD` (default `account`),
   `ACCOUNT_LOGIN`, `ACCOUNT_PASSWORD`, `RECAPTCHA_CLIENTID`,
   `RECAPTCHA_CLIENTSECRET`, `KEYCLOAK_ACCOUNTS` and the `RESTRICT_USERS` alias.
   `KEYCLOAK_REDIRECT_URI` now defaults to `<APP_URL>/index.php` (this
   application's callback, not sync's `/api/auth/callback`).
2. **`src/Auth/AuthConfig.php`** — single read/validate entry point:
   `method()`, `isOpen()`, `usesAccount()`, `usesKeycloak()`, `loginMatches()`,
   `captchaEnabled()`, `accounts()`, `problems()` and `assertValid()`. Rules:
   valid enum; account login must be an e-mail; password at least 12 characters,
   different from the login and not a published default; captcha keys set
   together; every `KEYCLOAK_*` value present in keycloak mode.
   `AuthConfigException` carries the operator-facing message.
3. **`public/bootstrap.php` / `bin/bootstrap.php`** — validate at the top of the
   existing `try`. Web requests get a 503 page that always lists the problems
   (they contain no secrets and are unusable without them); CLI scripts write to
   `STDERR` and exit `1`.
4. **`src/Auth/Session.php`** — store `auth_method` on login, destroy sessions
   whose method no longer matches (covers upgrades without the key) with a
   warning flash, and add `loginOpen()` for the virtual `Administrator`
   (id `0`) used by `none`.
5. **`src/Auth/Recaptcha.php`** — reCAPTCHA v3 verifier over
   `HttpClientInterface`; `fromEnv()` returns `null` when the keys are absent, so
   the login page skips the check entirely.
6. **`public/index.php`** — mode-gated control flow: early redirect for `none`,
   SSO setup redirect and callbacks only in `keycloak`, form handling only in
   `account`, captcha verification before the credential comparison, form vs
   button rendering, and the nonce-protected reCAPTCHA script.
7. **`public/auth.php`**, **`public/setup.php`**, **`public/manage_users.php`**,
   **`src/View/View.php`** — open mode signs every visitor in and hides logout;
   setup shows an env-managed notice for `account` and an e-mail-only form for
   `keycloak`; the users page shows a mode banner and stores addresses without
   passwords.
8. **`src/Security/Security.php`** — add the Google hosts to `script-src` and
   `connect-src` and emit a `frame-src` whenever the captcha is enabled.
9. **Config templates** — `docker/.env.example` documents the new block with
   `AUTH_METHOD=account`; `docker/docker-compose.test.yml` runs the integration
   suite with `AUTH_METHOD=none`.
10. **Locales** — six new keys and updated `KEYCLOAK_ACCOUNTS` wording in all
    seven catalogs.
11. **Tests** — `tests/auth_test.php` spawns one subprocess per scenario (the
    constants cannot be redefined in-process) covering a valid account, missing
    and weak password, password equal to login, non-e-mail login, published
    default, captcha pairing, keycloak completeness, derived redirect URI, the
    alias and its precedence, `none` and an unknown method. `tests/run.php` also
    exercises `Recaptcha` with the fake HTTP client.

## Risks

- **Breaking default.** `AUTH_METHOD` defaults to `account`, so an installation
  without `ACCOUNT_LOGIN`/`ACCOUNT_PASSWORD` now refuses to boot with a 503 page
  instead of showing a local password form. This is intentional (fail closed) and
  is called out in the release notes, `docs/setup.md` and the 503 page itself.
- **`none` removes authentication.** It is only safe behind a trusted network or
  an authenticating proxy; the app logs a warning on every request and the docs
  repeat the warning.
- **Environment credentials cannot be rotated per user** and are readable by
  anyone who can read the environment. They are compared in constant time and
  never hashed into the database, so a database leak does not expose them.
- **Session invalidation on upgrade.** Existing sessions survive one request and
  are then destroyed with "The sign-in method changed. Please sign in again."
  Users must sign in once after deploying.
- **Users page is informational in `account`/`none` mode.** Rows are kept but no
  longer grant access; legacy password hashes stay in the table and are never
  read.
- **reCAPTCHA adds a third-party dependency** to the login page and widens the
  CSP. Leaving both keys empty keeps the previous behaviour.
