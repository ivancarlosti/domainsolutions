# Domain Solutions

DDNS, AWS Route 53 records, registrar domain portfolios and renewal alerts in one
console.

Domain Solutions replaces the previous DDNS-only interface with a multi-module
operations console. It keeps the router-friendly DDNS endpoint, adds a unified
registrar pool, and makes expiry and silent-client alerts configurable from the
browser.

<!-- buttons -->
[![Stars](https://img.shields.io/github/stars/ivancarlosti/domainsolutions?label=⭐%20Stars&color=gold&style=flat)](https://github.com/ivancarlosti/domainsolutions/stargazers)
[![Watchers](https://img.shields.io/github/watchers/ivancarlosti/domainsolutions?label=Watchers&style=flat&color=red)](https://github.com/sponsors/ivancarlosti)
[![Forks](https://img.shields.io/github/forks/ivancarlosti/domainsolutions?label=Forks&style=flat&color=ff69b4)](https://github.com/sponsors/ivancarlosti)
[![Downloads](https://img.shields.io/github/downloads/ivancarlosti/domainsolutions/total?label=Downloads&color=success)](https://github.com/ivancarlosti/domainsolutions/releases)
[![GitHub commit activity](https://img.shields.io/github/commit-activity/m/ivancarlosti/domainsolutions?label=Activity)](https://github.com/ivancarlosti/domainsolutions/pulse)
[![GitHub Issues](https://img.shields.io/github/issues/ivancarlosti/domainsolutions?label=Issues&color=orange)](https://github.com/ivancarlosti/domainsolutions/issues)  
[![License](https://img.shields.io/github/license/ivancarlosti/domainsolutions?label=License)](LICENSE)
[![GitHub last commit](https://img.shields.io/github/last-commit/ivancarlosti/domainsolutions?label=Last%20Commit)](https://github.com/ivancarlosti/domainsolutions/commits)
[![Security](https://img.shields.io/badge/Security-View%20Here-purple)](https://github.com/ivancarlosti/domainsolutions/security)
[![Code of Conduct](https://img.shields.io/badge/Code%20of%20Conduct-2.1-4baaaa)](https://github.com/ivancarlosti/domainsolutions?tab=coc-ov-file)
<!-- endbuttons -->

## Screenshots

The screenshots use the light theme with demo data. Every hostname, IP address and
credential shown is a documentation example (`example.com`, RFC 5737 addresses and
AWS' published sample key), never production data.

| Sign in | First-run setup |
| --- | --- |
| [![Sign-in screen with Keycloak SSO and local account form](docs/screenshots/01-login.png)](docs/screenshots/01-login.png) | [![Setup wizard for creating the first administrator](docs/screenshots/02-setup-wizard.png)](docs/screenshots/02-setup-wizard.png) |

| Dashboard | DDNS entries |
| --- | --- |
| [![Dashboard with domain, DDNS and alert counters plus recent activity](docs/screenshots/03-dashboard.png)](docs/screenshots/03-dashboard.png) | [![DDNS entries with enabled, silent and disabled hostnames](docs/screenshots/04-manage-ddns.png)](docs/screenshots/04-manage-ddns.png) |

| AWS credentials | Registrar domain pool |
| --- | --- |
| [![Encrypted Route 53 credentials and approved FQDN patterns](docs/screenshots/05-manage-aws.png)](docs/screenshots/05-manage-aws.png) | [![Registrar pool across supported providers](docs/screenshots/06-registrars.png)](docs/screenshots/06-registrars.png) |

| Alerts | Users |
| --- | --- |
| [![Active expiry and silent-client alerts with delivery history](docs/screenshots/07-alerts.png)](docs/screenshots/07-alerts.png) | [![Local password and SSO-only user accounts](docs/screenshots/08-manage-users.png)](docs/screenshots/08-manage-users.png) |

| DDNS logs | Settings |
| --- | --- |
| [![Paginated DDNS audit log with update and error entries](docs/screenshots/09-view-logs.png)](docs/screenshots/09-view-logs.png) | [![Locale, theme, alert rules, SMTP and runtime health settings](docs/screenshots/10-settings.png)](docs/screenshots/10-settings.png) |

## Modules

| Module | What it does |
| --- | --- |
| Dashboard | DDNS health, domain renewals, active alerts and provider status |
| DDNS | IPv4/IPv6 hostnames, hashed client credentials, TTL, enable/disable, logs |
| AWS credentials | Encrypted Route 53 credentials, approved FQDN patterns, connection test |
| Registrars | Unified ENOM, OpenSRS, OpenProvider, 101Domain and AWS Route 53 Domains pool |
| Alerts | SMTP-configurable domain expiry and silent-client notifications |
| Users | Accounts allowed to sign in (SSO registry; environment credentials in `account` mode) |
| Settings | Defaults, alert rules, SMTP, runtime health |
| Toolbox | `dig`, `nslookup`, `delv`, `rdap`, `whois` and `nc` checks in pure PHP |
| API access | Named `/api/v1` keys with IP allow-lists, rotation and a request log |
| Logs | DDNS audit trail with pagination |

The interface is available in English, Brazilian Portuguese, Spanish, French,
Simplified Chinese, Hindi and Arabic (RTL), with light, dark and system themes.

## Requirements

* Docker Compose
* PHP 8.6 (bundled in the image) with mysqli, mbstring and curl
* MySQL 8 / MariaDB 12.3
* An AWS Route 53 hosted zone for DDNS
* Optional: Keycloak for SSO
* Optional: ENOM, OpenSRS, OpenProvider or 101Domain reseller credentials
* Optional: AWS Route 53 Domains credentials (or reuse the stored Route 53 credentials)

## Quick start

```bash
mkdir domainsolutions && cd domainsolutions
curl -o .env.example https://raw.githubusercontent.com/ivancarlosti/ddnsonroute53/main/docker/.env.example
curl -o docker-compose.yml https://raw.githubusercontent.com/ivancarlosti/ddnsonroute53/main/docker/docker-compose.yml
cp .env.example .env
```

Edit `.env` and set at least:

* `APP_SECRET` - `openssl rand -hex 32`
* `SETUP_TOKEN` - a long random value
* `DB_*`
* `AUTH_METHOD` - `account` (default), `keycloak` or `none`
  * `account` also needs `ACCOUNT_LOGIN` and `ACCOUNT_PASSWORD` (12+ characters)
  * `keycloak` needs `KEYCLOAK_*` and at least one row in the users table
  * `none` opens the dashboard to anyone who can reach the port

Then start the stack:

```bash
docker compose pull && docker compose up -d
```

Sign in at `/index.php`. Only with `AUTH_METHOD=keycloak` you also open
`/setup.php?token=YOUR_SETUP_TOKEN` first to register the Keycloak account that may
sign in.

The default published port is `5666`. Put a reverse proxy in front of it for TLS
and set `APP_URL` to the public HTTPS URL. Override `HOST_PORT` to publish a
different host port. The default Compose network enables IPv6, so toolbox probes
using `family: ipv6` work whenever the Docker host has IPv6 connectivity.

If port `80` is already in use or the container must use the host network stack
directly (for example for full IPv6 connectivity), download
`docker/docker-compose.host.yml` next to `.env` and start it instead:

```bash
docker compose -f docker-compose.host.yml up -d
```

In host mode the app listens on the host at `HTTP_PORT` (default `5666`), and
`DB_SERVER` should normally be `127.0.0.1` for a database on the same host.

## Security defaults

* DDNS passwords are hashed with `password_hash`; legacy plaintext passwords are
  migrated on upgrade.
* AWS secret keys and the SMTP password are encrypted with `APP_SECRET`
  (`sodium_crypto_secretbox`) and masked in the UI.
* CSRF tokens protect every state-changing form; logout is POST-only.
* Login and DDNS authentication failures are rate-limited.
* `AUTH_METHOD` enables exactly one sign-in method. `account` compares the
  environment pair with `hash_equals`, `keycloak` validates the authorization-code
  flow, and `none` is meant for proxied deployments only (it logs a warning).
* Setup requires `SETUP_TOKEN`; it is only used by `AUTH_METHOD=keycloak` and locks
  itself after the first account.
* Sessions use HttpOnly, SameSite=Lax cookies and idle expiry.
* Responses include CSP, HSTS (over HTTPS), `nosniff`, frame denial and a strict
  referrer policy.
* Unknown DDNS hostnames and bad credentials return the same response.
* API keys are stored as SHA-256 hashes with an 11-character prefix; the plaintext
  is shown once and rotation invalidates the old secret.
* The toolbox refuses loopback, link-local and cloud metadata addresses, and every
  network operation has a timeout and a byte cap.

See [docs/security.md](docs/security.md) for deployment hardening.

## DDNS endpoint

```text
https://[FQDN]:[PASSWORD]@domains.example.com/update.php?hostname=[FQDN]&myip=[IP]
```

Supported responses: `good`, `nochg`, `badauth`, `notfqdn`, `dnserror`, `abuse`.

* `A` records accept IPv4; `AAAA` records accept IPv6.
* `hostname` must match an approved exact FQDN or a `*.example.com` wildcard.
* A repeated IP still updates `last_seen_at`, so silent-client alerts remain
  accurate.
* Missing/changed IPs update Route 53 with the configured TTL.

See [docs/ddns.md](docs/ddns.md) and [docs/api.md](docs/api.md).

## Registrars

| Provider | List | Expiry | Auto-renew | Lock | Nameservers | Notes |
| --- | --- | --- | --- | --- | --- | --- |
| ENOM | Yes | Yes | Yes | - | - | token replaces the password; status derived from expiry |
| OpenSRS | Yes | Yes | Yes | Yes | - | status is derived; list returns no nameservers |
| OpenProvider | Yes | Yes | Yes | Yes | Yes | full capability set |
| 101Domain | Yes | Yes | Yes | Derived | Yes | **beta** |
| AWS Route 53 Domains | Yes | Yes | Yes | Yes | - | status derived from expiry; IAM needs `route53domains:ListDomains` |

Fields a provider does not return are displayed as `—`; they are never guessed.
A sync upserts domains, tracks `last_seen_at`, and soft-deletes missing domains
only after a fully successful response.

AWS Route 53 Domains uses the Route 53 Domains API (`ListDomains`), not Route 53
DNS. Set `AWS_REGISTRAR_USE_DDNS_CREDENTIALS=true` to reuse the AWS credentials
already stored on the **AWS credentials** page, or provide dedicated
`AWS_REGISTRAR_*` credentials. The IAM principal needs
`route53domains:ListDomains`.

See [docs/registrars.md](docs/registrars.md#where-to-get-each-credential) for
credential setup, validated IAM policies and troubleshooting.

## Toolbox and REST API

The **Toolbox** page runs `dig`, `nslookup`, `delv`, `rdap`, `whois` and `nc`
equivalents in pure PHP — the image ships no shell binaries. Targets are
validated before any socket opens and loopback, link-local and cloud metadata
addresses are refused. DNSSEC is validated by a DNS-over-HTTPS resolver that
reports the `AD` flag. RDAP lookups are bounded by a cross-process concurrency
gate, short queue and response cache so bursts of slow upstream calls return
HTTP 429 instead of exhausting PHP-FPM workers. See
[docs/toolbox.md](docs/toolbox.md).

**API access** issues named `/api/v1` keys, each with an optional IPv4/IPv6
allow-list and a per-key rate limit. The API is off until an administrator
enables it, and every call is written to a prunable request log.

```bash
curl -sS https://ddns.example.com/api/v1/domains \
  -H "Authorization: Bearer $DS_API_KEY"
```

See [docs/api.md](docs/api.md) for the endpoints, error codes and tool examples.

## Scheduled jobs

```cron
*/15 * * * * docker exec domainsolutions php /var/www/html/bin/registrars-sync.php --due
*/15 * * * * docker exec domainsolutions php /var/www/html/bin/domain-alerts.php
15 3 * * *   docker exec domainsolutions php /var/www/html/bin/maintenance.php
```

`bin/registrars-sync.php` accepts `--provider=openprovider`; `--due` honours
**Settings > Automatic registrar sync** (for example once a day). Without
`--due` it forces a full sync immediately. `--queue` drains sync jobs enqueued
by the web interface in the background.
`bin/domain-alerts.php` accepts `--dry-run` and `--test=you@example.com`.
`bin/opensrs-probe.php`, `bin/enom-probe.php` and `bin/openprovider-probe.php`
diagnose a provider that authenticates but lists no domains: each prints masked
credentials, the provider reply and a verdict.

The same actions are available in the Registrars, Alerts and Settings pages.

## Development

```bash
composer install
composer lint
composer test

# Integration tests with MariaDB (rebuild after changing src/, public/ or migrations/)
docker compose -f docker/docker-compose.test.yml build app
docker compose -f docker/docker-compose.test.yml run --rm app
```

See [docs/testing.md](docs/testing.md) for details.

## Documentation

* [Configuration](docs/configuration.md)
* [Setup and SSO](docs/setup.md)
* [DDNS](docs/ddns.md)
* [Registrars](docs/registrars.md)
* [Alerts](docs/alerts.md)
* [Toolbox](docs/toolbox.md)
* [Security](docs/security.md)
* [HTTP API](docs/api.md)
* [Migrations](docs/migrations.md)
* [Internationalization and themes](docs/i18n-theme.md)
* [Testing](docs/testing.md)

## Route 53 IAM policy

Replace `YOURZONEID` and `subdomain.example.com.` with your values.

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Effect": "Allow",
      "Action": [
        "route53:ChangeResourceRecordSets",
        "route53:ListResourceRecordSets"
      ],
      "Resource": "arn:aws:route53:::hostedzone/YOURZONEID",
      "Condition": {
        "ForAllValues:StringLike": {
          "route53:ChangeResourceRecordSetsNormalizedRecordNames": [
            "*.subdomain.example.com."
          ]
        }
      }
    },
    {
      "Effect": "Allow",
      "Action": "route53:GetChange",
      "Resource": "*"
    }
  ]
}
```

## DDNS client examples

TP-Link Omada custom update URL:

```text
https://[USERNAME]:[PASSWORD]@subdomain.example.com/update.php?hostname=[DOMAIN]&myip=[IP]
```

UniFi Cloud Gateway custom server:

```text
subdomain.example.com/update.php?hostname=%h&myip=%i
```

The DDNS username is accepted for client compatibility; authentication uses the
per-entry DDNS password.

<!-- footer -->
---

## 🧑‍💻 Consulting and technical support
* For personal support and queries, please submit a new issue to have it addressed.
* For commercial related questions, please [**contact me**][ivancarlos] for consulting costs.

[cc]: https://docs.github.com/en/communities/setting-up-your-project-for-healthy-contributions/adding-a-code-of-conduct-to-your-project
[contributing]: https://docs.github.com/en/articles/setting-guidelines-for-repository-contributors
[security]: https://docs.github.com/en/code-security/getting-started/adding-a-security-policy-to-your-repository
[support]: https://docs.github.com/en/articles/adding-support-resources-to-your-project
[it]: https://docs.github.com/en/communities/using-templates-to-encourage-useful-issues-and-pull-requests/configuring-issue-templates-for-your-repository#configuring-the-template-chooser
[prt]: https://docs.github.com/en/communities/using-templates-to-encourage-useful-issues-and-pull-requests/creating-a-pull-request-template-for-your-repository
[funding]: https://docs.github.com/en/articles/displaying-a-sponsor-button-in-your-repository
[ivancarlos]: https://ivancarlos.me
