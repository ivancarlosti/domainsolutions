# Network toolbox and REST API

- **Date:** 2026-12-02
- **Status:** Implemented
- **Scope:** `migrations/`, `src/Tools/`, `src/Api/`, `src/ServiceFactory.php`,
  `src/View/View.php`, `src/Settings/SettingsRepository.php`, `public/tools.php`,
  `public/manage_api.php`, `public/api.php`, `public/style.css`, `Dockerfile`,
  `locales/*.json`, `docs/`, `tests/`, `README.md`

## Context

The console already lists domains from every registrar and manages DDNS, but
operators still need a terminal for the daily network checks (DNS records,
WHOIS, RDAP, DNSSEC, port reachability) and there is no machine-readable access
to the domain inventory. The image never shipped `dig`, `whois`, `nc` or `delv`,
so shelling out is not an option.

Everything that must be configured per deployment already lives in the database
(`settings`) or in encrypted repository rows, and `APP_SECRET` is available for
secrets. API configuration must follow the same rule: no new `.env` variables.

## Goal

1. Add an authenticated **Toolbox** page that runs `nslookup`, `dig`, `rdap`,
   `whois`, `delv` and `nc` equivalents in pure PHP, with an explanation of what
   each tool does, how to read the output and what its limits are.
2. Add a **REST API** (`/api/v1`) that exposes domain details (registrar,
   expiration, status, renewal, nameservers) and lets a client call every
   toolbox tool.
3. Store **multiple named API keys in the database**, each with a label,
   rotation, revocation, an IPv4/IPv6 `IP`/CIDR allow-list and a per-key rate
   limit. Keys are only ever stored hashed and are displayed once.

## Steps

1. **Migration `009_toolbox_api.php`** — `api_keys` and `api_request_log`
   tables plus the `api_enabled`, `api_rate_limit_per_minute` and
   `api_log_retention_days` settings defaults.
2. **`src/Tools/`** — `ToolResult`, `ToolDescriptor`, `ToolInterface`,
   `ToolException`, `ToolTarget`, `DnsAnswer`, `DnsRecord`,
   `DnsResolverInterface`, `SystemDnsResolver`, `DohDnsResolver`, the six tools,
   `RdapClient`, `WhoisClient`, `NetcatClient` and the `Toolbox` registry.
3. **`src/Api/`** — `IpMatcher` (IPv4/IPv6/CIDR), `ApiKeyRepository`,
   `ApiRateLimiter`, `ApiAuth`, `ApiException`, `ApiResult`, `ApiRouter`.
4. **`public/api.php`** front controller and a Docker nginx `location /api/`
   block so `/api/v1/...` reaches it; `/api.php?path=` remains a fallback.
5. **`public/manage_api.php`** — global toggle/rate limit, key creation,
   rotation, enable/disable, deletion and an IP restriction editor with IPv4,
   IPv6, single-address and CIDR examples.
6. **`public/tools.php`** — one card per tool with explanation, parameters,
   example and a result panel (summary, structured data, raw output).
7. **Locales** — every new string in all seven catalogs; nav entries.
8. **Docs** — `docs/toolbox.md`, extended `docs/api.md`, configuration and
   README updates.
9. **Tests** — unit coverage for `IpMatcher`, targets, DNS/RDAP/WHOIS parsing
   and toolbox dispatch; integration coverage for key lifecycle, IP rules,
   settings and the request log.
10. **Security review** — run the GitHub dependabot/code-scanning checks before
    and after the change.

## Result

Implemented as planned:

- `migrations/009_toolbox_api.php` creates `api_keys` and `api_request_log` and
  seeds `api_enabled`, `api_rate_limit_per_minute` and `api_log_retention_days`.
- `src/Tools/` holds the six tools, `Toolbox`, the DNS/DoH resolvers and the
  RDAP/WHOIS/netcat clients; `src/Net/IpMatcher.php` backs both the API
  allow-list and the toolbox SSRF rules.
- `src/Api/` holds `ApiAuth`, `ApiKeyRepository`, `ApiRateLimiter`, `ApiRouter`,
  `ApiException` and `ApiResult`; `public/api.php` is the front controller and
  the Docker nginx config maps `location /api/` to it.
- `public/tools.php` and `public/manage_api.php` provide the admin UIs, wired
  into the navigation in `src/View/View.php` with strings in all seven locales.
- `bin/maintenance.php` prunes the request log using the retention setting.
- Docs: new `docs/toolbox.md`, extended `docs/api.md`, `docs/testing.md` and the
  README (modules, security defaults, toolbox/API section, docs index).
- Tests: six unit checks (targets and forbidden addresses, tool dispatch errors,
  RDAP summary/redirects, key secret shape, `IpMatcher`), two integration checks
  (key lifecycle and request log/rate limiter/pruning) and `tests/pages_smoke.php`
  (renders the toolbox, API and dashboard pages, rejects an invalid tool target
  and creates a key through the API form); lint, unit (`31 checks`) and
  integration (`8 checks`) all pass.

## Risks

- **SSRF / arbitrary network probes.** The toolbox is admin-only and the API is
  key-only; `Target` validation, timeouts and byte caps are enforced and `nc`
  refuses loopback, link-local and cloud-metadata addresses.
- **DNSSEC without `delv`.** Validation is delegated to a DNS-over-HTTPS
  resolver that reports the AD flag; documented as resolver-validated.
- **Port 43 and DoH egress.** Networks that block WHOIS or DNS-over-HTTPS get a
  clear upstream error instead of a hang (timeouts + byte caps).
- **Secret hygiene.** Keys are random 192-bit values stored only as SHA-256
  hashes; the plaintext is shown once and rotation invalidates the old value.
- **Locale drift.** The existing completeness test fails the build if any
  catalog is missing a key, so translations are added in the same change. The
  tool catalog itself (names, usage, parameter text) is shared with the API and
  stays in English; the page around it is translated.
