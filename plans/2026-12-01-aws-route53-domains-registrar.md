# AWS Route 53 Domains registrar provider

- **Date:** 2026-12-01
- **Status:** Implemented
- **Scope:** `src/Registrar/AwsRoute53DomainsRegistrar.php`,
  `src/Registrar/RegistrarPool.php`, `src/ServiceFactory.php`,
  `bin/registrars-sync.php`, `public/registrars.php`, `public/settings.php`,
  `public/dashboard.php`, `tests/run.php`, `locales/*.json`,
  `docs/configuration.md`, `docs/registrars.md`, `docs/testing.md`, `README.md`,
  `docker/.env.example`

## Context

The registrar pool covered ENOM, OpenSRS, OpenProvider and 101Domain. Domains
registered through **AWS Route 53 Domains** were absent, even though the app
already stores AWS credentials for Route 53 DNS/DDNS. Route 53 Domains is a
separate service from Route 53 hosted zones: `ListDomains` returns a
`DomainSummary` with `DomainName`, `Expiry`, `AutoRenew` and `TransferLock`, and
no nameserver list or provider status text.

## Goal

Add AWS Route 53 Domains as a fifth registrar provider without guessing fields
it does not return and without requiring a second credential store when the
existing Route 53 credentials can be reused.

## Steps

1. Add `AwsRoute53DomainsRegistrar` using the AWS SDK
   `Route53DomainsClient`, paginated on `NextPageMarker` with `MaxItems=100`.
   The client always signs for `us-east-1`, because Route 53 Domains is global.
2. Credential resolution, in order:
   - `AWS_REGISTRAR_ACCESS_KEY_ID` + `AWS_REGISTRAR_SECRET_ACCESS_KEY`
     (+ optional `AWS_REGISTRAR_SESSION_TOKEN`);
   - `AWS_REGISTRAR_USE_DDNS_CREDENTIALS=true` reuses the encrypted Route 53
     credentials from the AWS credentials page (requires `APP_SECRET`);
   - `AWS_REGISTRAR_USE_DEFAULT_CREDENTIALS=true` uses the SDK default chain
     (environment, shared config, ECS/EC2 role).
3. Wire the optional `AwsCredentialsRepository` through `RegistrarPool` and its
   CLI/web call sites, leaving the pool constructor backward compatible.
4. Map the summary fields: expiry timestamp to UTC, `AutoRenew`/`TransferLock`
   booleans, status derived from expiry, provider status and nameservers empty.
5. Add unit tests with the SDK `MockHandler` for pagination, field mapping and
   redacted, actionable AccessDenied errors.
6. Add the provider label to every locale, translate the subtitle and
   environment help, and update configuration/registrar/testing docs and
   `.env.example`.

## Risks

- `ListDomains` has no nameservers or status text; the UI shows `—` and derives
  status from expiry instead of inventing values.
- Reusing the stored Route 53 credentials requires `APP_SECRET`; a missing or
  changed secret makes `configured()` return false instead of crashing the
  dashboard.
- The same IAM principal may be allowed for Route 53 DNS but not
  `route53domains:ListDomains`; the error names that permission.
- `AWS_REGISTRAR_USE_DEFAULT_CREDENTIALS` intentionally enables the provider even
  before a credential probe, so a broken instance role surfaces as a sync error
  instead of a silently missing provider.
- A profile returning an empty list is still protected by the existing sync
  rule: an empty response after a non-empty one keeps the previous data.
