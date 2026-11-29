# Registrars

The registrar pool normalizes domain data from four providers without hiding
which fields a provider actually returns.

## Capability matrix

| Capability | ENOM | OpenSRS | OpenProvider | 101Domain |
| --- | --- | --- | --- | --- |
| Domain list | Yes | Yes | Yes | Yes |
| Expiry | Yes | If returned | Yes | Yes |
| Auto-renew | - | If returned | Yes | Yes |
| Transfer lock | - | If returned | Yes | Derived |
| Nameservers | - | If returned | Yes | Yes |
| Status | Yes | Yes | Yes | Yes |
| Maturity | stable | stable | stable | beta |

Fields a provider does not expose are shown as `—`. The normalized `status` is:

`active`, `expired`, `pending`, `transferring`, `redemption`, `quarantine`,
`deleted`, `unknown`.

The original value is preserved in `provider_status`; registry status arrays are
preserved in `registry_statuses`. Statuses containing `prohibited` (for example
`clientTransferProhibited`) are treated as locks, not transfers or deletions.

## Configuration

Set the provider variables from [configuration.md](configuration.md). A provider
is skipped when its credentials are empty. Credentials are environment-only and
are never editable in the browser.

## Sync semantics

`bin/registrars-sync.php` (or **Sync now**) performs a full list call:

1. Acquire a per-provider file lock and mark the sync running.
2. Fetch domains with paginated provider calls.
3. Upsert every domain, updating `last_seen_at` and `last_synced_at`.
4. Soft-delete (`is_present=0`) domains missing from a **fully successful**
   response.
5. Record success/error, domain count, missing-expiry count and duration.

A provider returning an empty list after previously returning domains is treated
as a failure, so a transient API problem cannot wipe the pool. A failed request
never prunes data.

The CLI exits non-zero when a configured provider fails. `--provider=openprovider`
syncs one provider.

## Provider notes

* **ENOM** - `GetDomains` is requested as XML via POST. The adapter reads
  `DomainName`, `SLD`/`TLD`, expiry and status when present.
* **OpenSRS** - `GET_DOMAINS_LIST` uses the XCP OPS envelope. The XML response is
  normalized into associative arrays; only returned fields populate the domain.
* **OpenProvider** - `POST /v1/auth/login` obtains a bearer token, then
  `GET /v1/domains` is paginated.
* **101Domain** - `GET /v1/domains?page=&per_page=` is paginated and limited to 50
  per page. Lock state is derived from registry statuses such as
  `clientTransferProhibited` when no explicit lock field is returned. This
  provider is **beta** because its official API documentation is not publicly
  stable.

## Error handling

Provider errors are sanitized before they are stored or shown: URLs are replaced
and credential-like key/value pairs are redacted. A provider HTTP 429 or 5xx is
retried by the HTTP client with a short backoff. The sync state table keeps the
last error for the UI.

## Scheduled sync

```cron
*/15 * * * * docker exec domainsolutions php /var/www/html/bin/registrars-sync.php
```

The UI shows last success, last error, provider capability and beta status.
