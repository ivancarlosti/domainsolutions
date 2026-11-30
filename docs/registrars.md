# Registrars

The registrar pool normalizes domain data from four providers without hiding
which fields a provider actually returns.

## Capability matrix

| Capability | ENOM | OpenSRS | OpenProvider | 101Domain |
| --- | --- | --- | --- | --- |
| Domain list | Yes | Yes | Yes | Yes |
| Expiry | Yes | Yes | Yes | Yes |
| Auto-renew | - | Yes | Yes | Yes |
| Transfer lock | - | Yes | Yes | Derived |
| Nameservers | - | - | Yes | Yes |
| Status | Yes | Derived | Yes | Yes |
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
* **OpenSRS** - the live RWI host `rr-n1-tor.opensrs.net:55443` is the default
  (`horizon.opensrs.net` is the test environment). Requests use the XCP OPS
  envelope with `action=GET`, `object=DOMAIN` and `attributes.type=list`,
  authenticated with `X-Username` plus `X-Signature`
  (`md5(md5(body . api_key) . api_key)`). `domain_list` and `ext_results` are
  merged per page (`limit=100`, `page` starts at 0, `remainder` drives
  pagination) and normalized into associative arrays. Only returned fields
  populate the domain, and `is_success=0` is reported as an error instead of an
  empty list. Live accounts must whitelist the server IP in the OpenSRS panel.
* **OpenProvider** - `POST /v1/auth/login` obtains a bearer token, then
  `GET /v1/domains` is paginated.
* **101Domain** - `GET /v1/domains?page=&per_page=` is paginated and limited to 50
  per page. Lock state is derived from registry statuses such as
  `clientTransferProhibited` when no explicit lock field is returned. This
  provider is **beta** because its official API documentation is not publicly
  stable.

## OpenSRS troubleshooting

`bin/opensrs-probe.php` prints the exact XCP request the adapter sends (body and
headers), the raw response, and a hint for the returned `response_code`. The API
key is never printed - only its length and character class.

```bash
php bin/opensrs-probe.php                       # the GET DOMAIN / type=list call the sync makes
php bin/opensrs-probe.php --lookup              # minimal LOOKUP payload (credential check)
php bin/opensrs-probe.php --domain=example.com  # add the `domain` attribute
php bin/opensrs-probe.php --endpoint=https://horizon.opensrs.net:55443

# same thing inside the running container
docker exec domainsolutions php /var/www/html/bin/opensrs-probe.php
```

OpenSRS answers with HTTP 200 even on failure, so always read `is_success` and
`response_code`:

| Code | Meaning | Usual cause |
| --- | --- | --- |
| 400 | `Could not get credentials for reseller X` / `Access denied: invalid IP address` | Wrong `OPENSRS_USERNAME`, or the server IP is not whitelisted |
| 410 | Reseller authentication error | API key or username rejected |
| 415 | Registrant (end-user) authentication error | OpenSRS did not accept the reseller signature: the API key does not match the username (typically a **test** key against the **live** host), or the key/username carries stray whitespace |
| 465 | Invalid data | Malformed request attribute |

Checklist, in order:

1. `php bin/opensrs-probe.php --lookup` - an `is_success=1` reply (or code 210/211)
   proves username, signature, TLS and the IP allow-list are correct, so only the
   `type=list` payload can be at fault.
2. Test and live are separate environments with **different API keys**. Run
   `--endpoint=https://horizon.opensrs.net:55443` with the same credentials: if the
   test host accepts them, the key belongs to the test environment.
3. Look at the `WARNING` lines - trailing spaces, CRLF from a Windows-edited
   `.env`, or surrounding quotes all break the signature. The adapter trims
   credentials before signing, but the value itself still has to be correct.
4. Confirm the server public IP is listed under manage.opensrs.com > Account
   Settings > IP Access Rules, and that outbound TCP 55443 is allowed (the probe
   reports `HTTP status: 0` when it cannot connect).
5. Compare the printed body with the OpenSRS `get domain` example; the signature
   covers these exact bytes, so the adapter must send what it signed.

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
