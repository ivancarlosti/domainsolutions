# Domain Solutions Platform

## Context

The project is currently a single-purpose DDNS updater for AWS Route 53. It has
plaintext DDNS passwords, no CSRF protection, no registrar visibility, no alerting,
and only English copy. The repository is being rebranded to **Domain Solutions** and
extended into a unified DNS and domain operations console.

The existing application is page-per-module PHP with a MySQL/MariaDB database and a
Docker image that serves `public/` through nginx + PHP-FPM. The rewrite keeps that
deployment model but introduces a small PSR-4 application layer, migrations, and
shared view components.

## Goal

Deliver a production-ready release that provides:

1. DDNS over AWS Route 53 with IPv4/IPv6, hashed credentials, approved-FQDN
   enforcement, rate limiting, and silent-client tracking.
2. A unified registrar domain pool for ENOM, OpenSRS, OpenProvider, and 101Domain
   with capability-gated status, expiry, auto-renew, lock, and nameserver data.
3. Configurable SMTP settings and deduplicated domain-expiry / silent-client alerts.
4. Seven locales (including RTL Arabic) and light/dark/system themes.
5. Security hardening, migrations, automated tests, CI, and complete documentation.

## Steps

1. **Foundation** - add `src/` PSR-4 autoloading, `bootstrap.php`, `auth.php`,
   migration runner, CSRF/session hardening, security headers, setup token, health
   endpoint, and CLI bootstrap.
2. **Branding and UI** - new layout, navigation, logo/favicon, CSS design tokens,
   translation catalogs, locale/theme negotiation, RTL support, accessible
   switchers, and rebuilt tables with server-side sorting and pagination.
3. **DDNS and Route 53** - DDNS repository/service, password hashing migration,
   `last_seen_at`, `record_type`, IPv6, approved-FQDN matching, A/AAAA validation,
   rate limiting, encrypted AWS secret, credential test, and maintenance CLI.
4. **Registrar pool** - HTTP client with retries/redaction, four provider adapters,
   capability metadata, schema, repository, sync service with soft-delete pruning,
   CLI sync, and unified registrar UI.
5. **Alerts and SMTP** - settings repository/UI, encrypted SMTP password, PHPMailer
   transport, alert engine with dedupe/repeat/resolve, alert history, and CLI.
6. **Hardening and release** - unit/integration tests, CI, Dependabot, docs,
   screenshots, security re-check, and `8.0.0` release.

## Risks

- ENOM and OpenSRS documentation endpoints are unreliable; adapters are fixture
  tested and fields missing from a provider response are shown as unavailable.
- 101Domain official documentation is behind Cloudflare; it ships as beta and is
  capability-gated.
- Existing DDNS passwords are plaintext; the migration hashes them before clearing
  the legacy column. Existing clients keep sending the same password.
- `last_update` currently updates on every row change; a migration removes
  `ON UPDATE` so silent-client detection is accurate.
- Large scope; each phase leaves the application runnable and independently
  testable.
- Translation quality requires native review; catalogs and placeholder parity are
  enforced by tests.
