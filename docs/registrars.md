# Registrars

The registrar pool normalizes domain data from five API providers without hiding
which fields a provider actually returns. Registro.br is supported as a manual
provider because it has no domain-list API; see below.

## Capability matrix

| Capability | ENOM | OpenSRS | OpenProvider | 101Domain | AWS Route 53 Domains | Registro.br (manual) |
| --- | --- | --- | --- | --- | --- | --- |
| Domain list | Yes | Yes | Yes | Yes | Yes | Manual |
| Expiry | Yes | Yes | Yes | Yes | Yes | RDAP |
| Auto-renew | Yes | Yes | Yes | Yes | Yes | - |
| Transfer lock | - | Yes | Yes | Derived | Yes | - |
| Nameservers | - | - | Yes | Yes | - | RDAP |
| Status | Derived | Derived | Yes | Yes | Derived | RDAP |
| Maturity | stable | stable | stable | beta | stable | manual |

Fields a provider does not expose are shown as `—`. The normalized `status` is:

`active`, `expired`, `pending`, `transferring`, `redemption`, `quarantine`,
`deleted`, `unknown`.

The original value is preserved in `provider_status`; registry status arrays are
preserved in `registry_statuses`. Statuses containing `prohibited` (for example
`clientTransferProhibited`) are treated as locks, not transfers or deletions.

## Configuration

Registrar credentials are read from environment variables (or their `*_FILE`
secret variants) at boot. Put them in `docker/.env` and recreate the container
with `docker compose up -d`; `restart` keeps the old environment. A provider is
skipped when its credential source is not configured (empty environment values,
or disabled AWS credential flags). Credentials are never editable in the browser,
except that AWS Route 53 Domains can reuse the AWS credentials already stored on
the **AWS credentials** page.

### Where to get each credential

#### ENOM

1. Sign in to the ENOM reseller account at <https://cp.enom.com/>.
2. Allow-list the server's egress IP under **Resellers > Manage > API** for the
   live environment (the ENOM probe prints the address).
3. Open <https://cp.enom.com/apitokens/> and generate an API token.
4. Set `ENOM_UID` to the account login ID (not the e-mail address) and
   `ENOM_API_TOKEN` to the generated token. `ENOM_PW` is only a legacy fallback
   for password-only accounts and is ignored when `ENOM_API_TOKEN` is set.

References: <https://api.enom.com/docs/api-tokens> and
<https://support.enom.com/support/solutions/articles/201000065295-managing-your-api-access>.

#### OpenSRS

1. Sign in to the Reseller Control Panel as the **primary reseller**:
   <https://manage.opensrs.com/> (live) or
   <https://manage.test.opensrs.com/> (Horizon test).
2. Use the login shown next to the profile icon. Sub-users cannot authenticate
   to the API.
3. Open **Account Settings > gear icon > API settings** and copy the API key.
4. In **Account Settings > IP Access Rules > edit**, add the IPv4 address printed
   by `php bin/opensrs-probe.php --lookup --check-ip`. The live environment
   requires this; changes take up to 15 minutes.
5. Set `OPENSRS_USERNAME` and `OPENSRS_API_KEY`. Live and test environments issue
   different keys for the same username.

References: <https://domains.opensrs.guide/docs/quickstart> and
<https://support.opensrs.com/support/solutions/articles/201000063475-manage-opensrs-api-keys-and-ip-access-rules>.

#### OpenProvider

1. Sign in to the control panel at <https://cp.openprovider.eu/>.
2. Open **Account overview > Contact persons**, select or create the contact
   person that will call the API, open the **API** tab and enable API access.
3. Use that contact person's username (e-mail) and password as
   `OPENPROVIDER_USERNAME` and `OPENPROVIDER_PASSWORD`. These are not the
   panel-only login credentials of an account without API access.

References: <https://developer.openprovider.com/get-started.html> and
<https://developer.openprovider.com/api-keys.html>.

#### 101Domain

1. Sign in to <https://my.101domain.com/> as the **Primary User** with 2FA or SSO
   enabled. Sub-users cannot manage API keys.
2. Open **My Account > Developer Tools - API & MCP**.
3. Generate a key with at least the `domains:read` scope. Copy it immediately;
   the full key is shown only once.
4. Set `DOMAIN101_API_TOKEN`.

Reference: <https://help.101domain.com/kb/how-to-get-api-keys>.

#### AWS Route 53 Domains

Route 53 Domains is the registrar service; it is separate from Route 53 DNS
hosted zones. The adapter calls `ListDomains`, which returns the domain name,
expiry, auto-renew and transfer lock, and always signs for `us-east-1`.

1. Open the IAM console at <https://console.aws.amazon.com/iam/>.
2. Create an IAM user (programmatic access) or role and attach the
   **Route 53 Domains only** policy below, or the **DDNS + registrar** policy
   when the same principal also updates Route 53 DNS records.
3. Create an access key under **Security credentials > Access keys**
   (<https://docs.aws.amazon.com/IAM/latest/UserGuide/access-key-self-managed.html>).
4. Choose one credential source:
   - `AWS_REGISTRAR_ACCESS_KEY_ID` + `AWS_REGISTRAR_SECRET_ACCESS_KEY`
     (optionally `AWS_REGISTRAR_SESSION_TOKEN` for temporary credentials);
   - `AWS_REGISTRAR_USE_DDNS_CREDENTIALS=true` to reuse the credentials stored
     on the **AWS credentials** page (requires `APP_SECRET` to decrypt the
     secret);
   - `AWS_REGISTRAR_USE_DEFAULT_CREDENTIALS=true` to use the AWS SDK default
     chain (environment, shared config, ECS task role or EC2 instance role).
5. Confirm the domains are registered in the Route 53 Domains console
   (<https://console.aws.amazon.com/route53/domains>) in the same AWS account.

References: <https://docs.aws.amazon.com/Route53/latest/APIReference/API_domains_ListDomains.html>
and <https://docs.aws.amazon.com/service-authorization/latest/reference/list_amazonroute53.html>.

### AWS IAM policies

The policies below were validated against the AWS service authorization
reference: every action exists, the resources match the resource types the
actions support, and `route53:ChangeResourceRecordSetsNormalizedRecordNames` is a
valid multi-valued condition key for `ChangeResourceRecordSets`. A statement that
puts `route53:GetChange` and `route53domains:ListDomains` together with
`"Resource": "*"` is also valid; the policies below split them and scope
`GetChange` to `arn:aws:route53:::change/*` for least privilege. Replace
`Z0123456789ABCDEFGHIJ` with the hosted zone ID and `dns.example.com` with the
DDNS suffix used by the approved FQDNs. The condition key semantics and
normalization rules are documented at
<https://docs.aws.amazon.com/Route53/latest/DeveloperGuide/specifying-conditions-route53.html>.

#### Route 53 Domains only (registrar sync)

`ListDomains` has no resource-level permissions, so `Resource` must be `*`.

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "Route53DomainsListing",
      "Effect": "Allow",
      "Action": "route53domains:ListDomains",
      "Resource": "*"
    }
  ]
}
```

#### DDNS only (Route 53 DNS record updates)

`ChangeResourceRecordSets` and `ListResourceRecordSets` are scoped to one hosted
zone. `GetChange` is scoped to the change ARN; the current adapter does not wait
for propagation, but the permission is harmless and is required if an SDK
waiter or future change tracking is added.

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "DdnsRecordChanges",
      "Effect": "Allow",
      "Action": [
        "route53:ChangeResourceRecordSets",
        "route53:ListResourceRecordSets"
      ],
      "Resource": "arn:aws:route53:::hostedzone/Z0123456789ABCDEFGHIJ",
      "Condition": {
        "ForAllValues:StringLike": {
          "route53:ChangeResourceRecordSetsNormalizedRecordNames": [
            "*.dns.example.com"
          ]
        }
      }
    },
    {
      "Sid": "DdnsChangeStatus",
      "Effect": "Allow",
      "Action": "route53:GetChange",
      "Resource": "arn:aws:route53:::change/*"
    }
  ]
}
```

#### DDNS + registrar (combined)

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "DdnsRecordChanges",
      "Effect": "Allow",
      "Action": [
        "route53:ChangeResourceRecordSets",
        "route53:ListResourceRecordSets"
      ],
      "Resource": "arn:aws:route53:::hostedzone/Z0123456789ABCDEFGHIJ",
      "Condition": {
        "ForAllValues:StringLike": {
          "route53:ChangeResourceRecordSetsNormalizedRecordNames": [
            "*.dns.example.com"
          ]
        }
      }
    },
    {
      "Sid": "DdnsChangeStatus",
      "Effect": "Allow",
      "Action": "route53:GetChange",
      "Resource": "arn:aws:route53:::change/*"
    },
    {
      "Sid": "Route53DomainsListing",
      "Effect": "Allow",
      "Action": "route53domains:ListDomains",
      "Resource": "*"
    }
  ]
}
```

Policy notes:

- `ForAllValues:StringLike` applies to a multi-valued condition key. The DDNS
  adapter sends one record change per request, so all values in the request must
  match the pattern. `*` is an IAM wildcard, not a DNS wildcard.
- The condition key exists only for `ChangeResourceRecordSets`;
  `ForAllValues` evaluates to true when the key is absent, so
  `ListResourceRecordSets` is still allowed by the same statement. Split it into
  its own statement if you prefer the condition to appear only where it applies.
- Condition values must be normalized: lowercase, no trailing dot, and special
  DNS characters escaped as `\NNN` octal. `*.dns.example.com` allows any
  subdomain under `dns.example.com`; use
  `ForAllValues:StringEquals` with `["host.dns.example.com"]` for one record.
  The IAM `*` matches across labels, so it also matches
  `a.b.dns.example.com`; the approved FQDN list in the app remains the primary
  restriction, or use exact names with `StringEquals`.
- To match a **literal DNS wildcard record** named `*.dns.example.com`, use
  `ForAllValues:StringEquals` with `["\\052.dns.example.com"]` in JSON
  (`\052` is the octal code for `*`). The `StringLike` pattern above also matches
  that record because the IAM `*` consumes the escaped prefix.
- Add one statement per hosted zone, or put multiple hosted zone ARNs in the
  `Resource` array. Add every allowed suffix to the condition array.
- Optional hardening: add `route53:ChangeResourceRecordSetsActions` with
  `["UPSERT", "DELETE"]` under `ForAllValues:StringEquals` to prevent `CREATE`;
  the DDNS adapter only upserts and deletes.
- `route53:GetChange` also accepts `"Resource": "*"`; the
  `arn:aws:route53:::change/*` ARN is the least-privilege form.
- Do not add `route53:ListHostedZones` or `route53:GetHostedZone`; the adapters
  do not call them.

### Apply and verify

1. Add the variables to `docker/.env` (or the corresponding `_FILE` secrets).
2. Recreate the container so the new environment is read:
   `docker compose up -d` (not `restart`).
3. Check one provider at a time:
   `php bin/registrars-sync.php --provider=aws`,
   `--provider=opensrs`, `--provider=enom`, `--provider=openprovider` or
   `--provider=101domain`.
4. OpenSRS only: `php bin/opensrs-probe.php --lookup --check-ip` proves the
   username, signature and IP allow-list before the full sync.

## Registro.br manual domains

Registro.br does not publish a domain-list API. On the **Registrars** page, open
the **Add Registro.br domains** panel and enter one `.br` domain per line,
together with the expected RDAP entity handle that identifies the registrant —
for example `12.ABC.345/01DE-35` for `exemplo.com.br`, the registrant's CNPJ.
Dots, dashes, slashes and case are ignored when comparing.

The application queries public RDAP and checks every returned entity handle,
including nested entities. Verification is throttled to one domain every five
seconds by default, and the delay can be changed under **Settings > Automatic
registrar sync**:

* If the handle matches, the domain appears as an owned row and **cannot be
  removed** from the pool.
* If the handle does not match (or RDAP no longer has the domain), the row is
  shown in red with **No longer owned** and a trash button. Use it to remove an
  entry you do not own.
* **Verify now** re-checks every manual Registro.br entry. Results are persisted
  one domain at a time, so a transient failure later in the list does not mark
  earlier domains missing. A 404 or handle mismatch marks that row missing.
* A manual entry can be re-added with a different handle; the next verification
  decides whether it stays. Batch verification can take a while because it is
  intentionally rate-limited (five seconds by default); the container is
  configured to allow long-running administrator syncs.

## Sync semantics

`bin/registrars-sync.php` (or **Sync now**) performs a full list call:

1. Acquire a per-provider file lock and mark the sync running.
2. Fetch domains with paginated provider calls. Registro.br entries are verified
   against RDAP one by one.
3. Upsert every domain, updating `last_seen_at` and `last_synced_at`.
4. Mark (`is_present=0`) domains missing from a **fully successful** response.
   They stay visible in red with a trash button so the operator can review and
   remove them; owned domains cannot be deleted.
5. Record success/error, domain count, missing-expiry count and duration.

A provider returning an empty list after previously returning domains is treated
as a failure, so a transient API problem cannot wipe the pool. A failed request
never prunes data. Registro.br is the exception: an RDAP result with no matching
handles legitimately means the manual entries are no longer owned.

The CLI exits non-zero when a configured provider fails. `--provider=openprovider`
syncs one provider.

### Background sync and live status

The **Sync now** and **Sync all providers** buttons no longer run the provider
calls inside the browser request. They enqueue rows in `registrar_sync_jobs` and
redirect immediately. The same PHP-FPM worker finishes the response first
(`fastcgi_finish_request`) and then processes the queue, with a per-provider
file lock and the existing `registrar_sync_state` guard. This keeps slow
Registro.br RDAP batches (throttled per domain) from holding the page open.

While a job is pending or running, the registrars page polls
`registrars_sync_status.php` every two seconds. Provider cards, the stat
counters and a status banner update in place; when the batch finishes a toast
shows the summary and the first table page reloads. A job left behind by a
restarted worker is marked failed so it cannot block new syncs. If the container
is recreated mid-sync, run `php bin/registrars-sync.php --queue` to drain any
remaining queued rows (cron can run it as a safety net).

### Table loading and sorting

The domain table has no pagination block. The first 50 rows are rendered by PHP
and further rows load automatically as the page is scrolled (50 at a time,
rendered by `registrars_rows.php`). Sorting is server-side because only part of
the table is in the DOM: **Provider**, **Domain**, **Expires**, **Days left**,
**Auto-renew**, **Transfer lock**, **Nameservers** and **Last seen** are
sortable, with `NULL` values always last. The active sort is kept in the URL
(`?sort=locked&dir=desc`) so a refresh preserves it. Filters use the same state
and reset the list to the first page.

Without JavaScript the first 50 rows are still rendered and usable; only the
automatic loading, header sorting and live sync status require it.

## Provider notes

* **ENOM** - `GetDomains` is requested as XML via POST with `uid` and `pw`, where
  an **API token replaces the password** (`ENOM_API_TOKEN`, legacy `ENOM_PW`).
  `uid` is the account login ID. The call sends `Tab=IOwn`, `Display=100`,
  `Start` and `OrderBy=SLD` explicitly (the server default is 25) and pages on
  `TotalDomainCount`/`NextRecords`. Each `<domain>` carries `sld` + `tld`,
  `DomainNameID`, `expiration-date` and `auto-renew`; there is no status field,
  so the normalized status is derived from the expiry date, and lock/nameserver
  columns stay empty.
* **OpenSRS** - the live RWI host `rr-n1-tor.opensrs.net:55443` is the default
  (`horizon.opensrs.net` is the test environment). Requests use the XCP OPS
  envelope with `action=GET`, `object=DOMAIN` and `attributes.type=list`,
  authenticated with `X-Username` plus `X-Signature`
  (`md5(md5(body . api_key) . api_key)`, computed per request from the plain key
  in `OPENSRS_API_KEY` - see [Signature](#signature)). `domain_list` and
  `ext_results` are merged per page (`limit=100`, `page` starts at 0, `remainder`
  drives pagination) and normalized into associative arrays. Only returned fields
  populate the domain, and `is_success=0` is reported as an error instead of an
  empty list. When `type=list` answers `415` on a reseller profile, the adapter
  retries `GET_DOMAINS_BY_EXPIREDATE` and reads `exp_domains` instead of treating
  the account as empty. Live accounts must whitelist the server IP in the
  OpenSRS panel.
* **OpenProvider** - `POST /v1/auth/login` obtains a bearer token, then
  `GET /v1/domains?limit=100&offset=N` is paginated on `data.total`. Rows live
  in `data.results`; the adapter reads `registry_expiration_date`,
  `renewal_date`, `autorenew`, `name_servers`, `status` (`ACT`, `PEN`, `EXP`,
  ...) and `registry_statuses`. A non-zero `code`, a `desc` mentioning
  maintenance, or an HTTP error is reported instead of an empty list.
* **101Domain** - `GET /v1/domains?page=&per_page=` is paginated and limited to 50
  per page. Lock state is derived from registry statuses such as
  `clientTransferProhibited` when no explicit lock field is returned. This
  provider is **beta** because its official API documentation is not publicly
  stable.
* **AWS Route 53 Domains** - `ListDomains` (the Route 53 Domains registrar
  service, not Route 53 DNS) is paginated on `NextPageMarker` with
  `MaxItems=100`. Each `DomainSummary` returns `DomainName`, `Expiry`,
  `AutoRenew` and `TransferLock`; there is no nameserver list or status text, so
  the normalized status is derived from `Expiry`. Route 53 Domains is a global
  service and the adapter always signs for `us-east-1`; the IAM principal needs
  `route53domains:ListDomains`. Credentials come from
  `AWS_REGISTRAR_ACCESS_KEY_ID`/`AWS_REGISTRAR_SECRET_ACCESS_KEY`, from the
  stored Route 53 credentials when `AWS_REGISTRAR_USE_DDNS_CREDENTIALS=true`, or
  from the AWS SDK default chain when
  `AWS_REGISTRAR_USE_DEFAULT_CREDENTIALS=true`. Run
  `php bin/registrars-sync.php --provider=aws` to test the credentials and list
  the account.

## OpenSRS troubleshooting

`bin/opensrs-probe.php` prints the exact XCP request the adapter sends (body and
headers), the raw response, and a hint for the returned `response_code`. The API
key is never printed - only its length and character class.

```bash
php bin/opensrs-probe.php                       # the GET DOMAIN / type=list call the sync makes
php bin/opensrs-probe.php --lookup              # minimal LOOKUP payload (credential check)
php bin/opensrs-probe.php --lookup --check-ip   # also prints this host's public egress IP
php bin/opensrs-probe.php --domain=example.com  # add the `domain` attribute
php bin/opensrs-probe.php --endpoint=https://horizon.opensrs.net:55443

# same thing inside the running container
docker exec domainsolutions php /var/www/html/bin/opensrs-probe.php --lookup --check-ip
```

Run it from the **same host/container that runs the sync**: the `egress IP` it
prints is the address OpenSRS sees. A reverse proxy in front of the app does not
affect this call (it is outbound), but a forward proxy configured through
`HTTPS_PROXY`/`ALL_PROXY` does - the probe lists those variables and libcurl uses
them by default, and such a proxy can also rewrite or drop the `X-Username` and
`X-Signature` headers.

OpenSRS answers with HTTP 200 even on failure, so always read `is_success` and
`response_code`; `reply object: AUTHENTICATE` means the call never reached your
command:

| Code | Meaning | Usual cause |
| --- | --- | --- |
| 400 | `Could not get credentials for reseller X` | `OPENSRS_USERNAME` is not the reseller username (use the panel login, e.g. `reseller-user`, not `user@example.com`) |
| 400 | `Access denied: invalid IP address` | The printed `egress IP` is not covered by Account Settings > IP Access Rules (live host only) |
| 401 | `Authentication Failed` | The reseller exists but the signature did not verify: the API key does not belong to that username (wrong environment, regenerated key, or a key from another profile) |
| 410 | Reseller authentication error | API key or username rejected |
| 415 | `Authentication Error.` | Official meaning: "Registrant (end-user) authentication error. Invalid Password supplied." Usually the credential resolved to an **end-user/registrant** (an email, a sub-user or a domain-customer login), so it cannot list domains. A reseller account can also get `415` from the legacy `GET DOMAIN type=list` command when OpenSRS takes the end-user/cookie path; the adapter then retries `GET_DOMAINS_BY_EXPIREDATE`. See [LOOKUP succeeds but type=list returns 415](#lookup-succeeds-but-typelist-returns-415) |
| 460 | `Missing X-Username: header` / `Missing X-Signature: header` | The request left without credentials (empty env values, or a proxy stripped the headers) |
| 465 | Invalid data | Malformed request attribute |

Measured against both XCP hosts: an unknown username (email, or a value with a
trailing space) answers `400 Could not get credentials for reseller X.`; a known
reseller with a wrong key, an uppercase key, or a signature computed over other
bytes all answer `401 Authentication Failed`. `415` is the *registrant* variant
of that check, so on an end-user credential it means OpenSRS resolved
`X-Username` to an end-user account.

It is not a reliable end-user test on its own. A reseller profile whose RCP
shows **Account Settings > API settings**, with a matching key and an allowed
egress IP, can still answer `415` to the legacy `GET DOMAIN type=list` command
(measured 2026-12-01); the reply carries `mwi_reset_password_allowed` as `0`, so
that field is not a marker either. In that case OpenSRS took the end-user/cookie
path for the command, not for the credential. The adapter now treats `415` as a
signal to retry with `GET_DOMAINS_BY_EXPIREDATE`, the reseller-level listing
command.

The official response-code table says the same in its own words: `410` is
"Reseller authentication error" and `415` is "Registrant (end-user)
authentication error. Invalid Password supplied."
([codes](https://domains.opensrs.guide/docs/codes.md)); `401` and `460` are the
texts both hosts actually return and are not listed there.

### Signature

XCP has no API-key header: every POST carries `X-Username` plus `X-Signature`,
the double MD5 of the exact body being sent:

```text
X-Signature = md5( md5( body + api_key ) + api_key )      # lowercase hex, 32 chars
```

That is the line the official quick-start ships
(`md5(md5($xml . $api_key) . $api_key)`,
[quickstart](https://domains.opensrs.guide/docs/quickstart));
`OpenSrsRegistrar::request()` and `bin/opensrs-probe.php` implement it
identically, so the adapter already hashes the plain key for you:

* `.env` holds the **plain** key - `OPENSRS_API_KEY=...`, or
  `OPENSRS_API_KEY_FILE=/run/secrets/opensrs_key`. Nothing is stored encrypted,
  and a pre-computed signature does not belong in `.env`: it would cover other
  bytes and only fail.
* Test and live environments issue **different keys** for the same username.
* Credentials are `trim()`ed before signing, so a trailing space from an editor
  cannot change the digest - the remaining value must still be the panel login
  and the key of that profile.
* The digest covers the bytes actually POSTed. Re-indenting the XML, adding a
  newline or an HTTP layer appending a NULL changes it; the OpenSRS
  [troubleshooting guide](https://domains.opensrs.guide/docs/troubleshooting)
  lists those three cases (plus uppercase hex) as the usual suspects.

`--sign-only` prints the three values needed to compare with another client and
sends nothing. `--body-out=` stores the exact signed bytes (copying the body out
of a terminal appends a newline, which changes the digest) and `--body-file=`
re-signs bytes captured elsewhere:

```bash
php bin/opensrs-probe.php --sign-only --body-out=/tmp/body.xml   # 3 hashes, no request
php bin/opensrs-probe.php --sign-only --body-file=/tmp/body.xml  # sign captured bytes, don't send
php bin/opensrs-probe.php --body-file=/tmp/body.xml              # sign and POST those exact bytes
php bin/opensrs-probe.php --lookup=a.nu --pretty --sign-only     # reference client's 521-byte layout
```

`--expect=<hex>` turns that comparison into an exit code instead of a value to
read: it prints `expected … (MATCH|MISMATCH)`, exits `0`/`1`, and when a real
send was requested it refuses to POST anything on a mismatch. That is what a CI
step or a wrapper script should assert:

```bash
php bin/opensrs-probe.php --sign-only --body-file=/tmp/body.xml \
  --expect=aa290fdc62ad068c25fafc250e73c5e9
```

The default run signs the `GET DOMAIN type=list` body the sync posts (505 bytes);
`--lookup` signs a compact `LOOKUP` (381 bytes); `--lookup=<domain> --pretty`
signs the 521-byte indented `LOOKUP` used by the common reference clients. Those
three signatures are different and each is correct for its own bytes, so never
carry one hash across modes: a `type=list` value and a `LOOKUP` value from the
same account are not supposed to agree.

`/tmp/body.xml` is then the file to feed the client on the other platform; both
sides must print the same `first md5` and `X-Signature`.

A documented self-test for a local MD5 implementation is
`md5('ConnecttoOpenSRSviaSSL') = e787cc1d1951dfec4827cede7b1a0933`;
`tests/run.php` pins that vector and a frozen signature for the `type=list`
body, so a refactor cannot silently change what gets signed.

A client that works may sign a **differently formatted** envelope - a
pretty-printed `LOOKUP` with `standalone='no'`, single quotes and two-space
indentation - and still be correct: the digest covers the bytes *that client*
posts, not a canonical form. Two signatures are only comparable when they cover
identical bytes, so a different `body md5` between clients is expected and proves
nothing by itself. Re-sign the captured bytes instead
(`--sign-only --body-file=/tmp/body.xml`) to compare the algorithm. The suite
pins both shapes: the compact `type=list` body and the indented `LOOKUP` body
(521 bytes, `md5 e262ac1c9c75b7bc1caed2b60d2d1e1e`, signature
`e63d4fc53653fe6bf77f30f6a3c38fe7` under the placeholder key), plus the wrong
variants (one round, `md5(body)` only, uppercase digest, trailing newline, extra
indentation) that must all diverge.

Checklist, in order:

1. Read the `-- response --` block: `HTTP status: 0` is a network problem
   (outbound TCP 55443 blocked, DNS, proxy), not an authentication problem.
   `docker exec domainsolutions php -r 'var_dump((bool) fsockopen("rr-n1-tor.opensrs.net", 55443, $e, $s, 5));'`
   must print `true`.
2. `--lookup` - an `is_success=1` reply (or 210/211) proves the username, the
   signature and TLS are correct (a rejected source IP answers `400 Access denied:
   invalid IP address` or `555` instead). It does **not** prove the credential is
   a *reseller* one: `LOOKUP` answers for end-user logins too. If the RCP shows
   **Account Settings > API settings** and the egress IP is allowed, a `210`
   `LOOKUP` followed by `415` on the default payload is the legacy command path,
   not a wrong key: run `--expiredate`, `--top-domain=...` and
   `--as-subreseller=...` (see
   [LOOKUP succeeds but type=list returns 415](#lookup-succeeds-but-typelist-returns-415)).
   If the RCP has no API settings tab, the credential is end-user and cannot list
   domains.
3. Credentials: the API key comes from Reseller Control Panel > Account Settings
   > gear icon > API settings tab, of the **same profile** as the username. Test
   and live are separate environments with different keys, so a key that fails on
   both usually belongs to a different profile/sub-user.
4. Look at the `WARNING` lines - an email-style username, trailing spaces, CRLF
   from a Windows-edited `.env`, or surrounding quotes all break authentication.
   The adapter trims credentials before signing, but the value must still be
   correct. After editing `docker/.env` recreate the container with
   `docker compose up -d`; `restart` keeps the old environment.
5. Whitelist the `egress IP` printed by `--check-ip` (live host only), then re-run
   `--lookup`; a proxy or NAT device in front of the server changes the address
   OpenSRS sees, not the server's own IP.
6. Compare the printed body with the OpenSRS `get domain` example; the signature
   covers these exact bytes, so the adapter must send what it signed.
   `--sign-only` prints `body bytes`, `md5(body + key)` and `X-Signature` for the
   same payload without sending anything - the quickest way to diff against a
   client that works (see [Signature](#signature)). Match its action **and** its
   layout first (`--lookup=<domain> --pretty`), because a hash from a different
   body can never agree, even when both are correct.

### LOOKUP succeeds but `type=list` returns 415

This symptom has two causes. The RCP decides which one applies **before** you
change any credential:

| Request | Reseller login | End-user (registrant) login |
| --- | --- | --- |
| `LOOKUP` | accepted | accepted - domain availability is a public-facing call |
| `GET DOMAIN type=list` | accepted, unless the legacy command takes the end-user path | `415 Authentication Error.` |

Measured on both hosts (2026-12-01): a wrong digest answers `401 Authentication
Failed` and a missing header `460` for `LOOKUP` as well, and an unknown username
answers `400`. So `is_success=1` on `LOOKUP` proves the username and the key
belong together - it cannot prove the pair is a **reseller** pair.

#### Case A - the credential is end-user (registrant)

The RCP has **no Account Settings > API settings tab** (the domain-owner "Manage
Web Interface"). That login cannot list domains, no matter which key is copied.
Fix - use the *reseller* credential, not the customer one:

1. Sign in to the Reseller Control Panel ([manage.opensrs.com](https://manage.opensrs.com)
   live, [manage.test.opensrs.com](https://manage.test.opensrs.com) Horizon) as
   the primary reseller - not as a domain customer, a sub-user or with the
   account e-mail. The login shown next to the profile icon is
   `OPENSRS_USERNAME`.
2. **Account Settings > gear icon > API settings tab**: that key is
   `OPENSRS_API_KEY`. A panel without that tab cannot issue a reseller key; if
   that is all you have, the domains belong to a reseller profile whose
   credentials you need.
3. **Account Settings > IP Access Rules > edit**: add the `egress IP` printed by
   `--check-ip`. Changes take up to 15 minutes.
4. Recreate the container so the new environment is read (`docker compose up -d`,
   not `restart`), then repeat `--lookup --check-ip` and the default payload.

Re-copying the same key does not help: a mangled key fails `LOOKUP` too (`401`).
`410` (rather than `415`) is the reseller-side variant of the same rejection.

#### Case B - the credential is a reseller but the legacy command takes the end-user path

A profile whose RCP **does** show **Account Settings > API settings**, with a
matching key and an allowed egress IP, can still get `415` from the legacy
`GET DOMAIN type=list` command (measured 2026-12-01). The reply carries
`<item key="mwi_reset_password_allowed">0</item>`, so that field is not an
end-user marker. The official `get domain type=list` example carries a top-level
`domain` attribute that the compact request does not send, which is one way the
server can fall back to the end-user/cookie path.

Test the alternatives from the same container and IP:

```bash
php bin/opensrs-probe.php --expiredate
php bin/opensrs-probe.php --top-domain=yourdomain.com
php bin/opensrs-probe.php --domain=yourdomain.com
```

- `--expiredate` sends `GET_DOMAINS_BY_EXPIREDATE`, the reseller-level listing
  command. `is_success 1` with `exp_domains: N` proves the account can list
  domains. The adapter now retries this command automatically when `type=list`
  answers `415`; it still fails fast on `400`/`401`/`460`.
- If `exp_domains: 0`, the domains may belong to a sub-reseller: add
  `--as-subreseller=<username>` from **Account Settings > Sub-Reseller**.
- `--top-domain` and `--domain` test whether the missing `domain` attribute is
  the trigger. If either answers `200`, the standard `type=list` request is
  missing a required attribute.
- If `--expiredate` also answers `415`, the credential really is end-user or has
  no reseller scope: contact OpenSRS support with the probe output.

After changing the code or `.env`, rebuild/recreate the container
(`docker compose up -d`, not `restart`) and run
`php bin/registrars-sync.php --provider=opensrs`; a successful run reports
`opensrs ok: N domains`.

### Registering from n8n (`SW_REGISTER`)

A registration workflow that builds the envelope in a Code node and posts it with
an HTTP Request node needs no special formula: `md5(md5(xmlBody + apiKey) +
apiKey)` over that exact string is correct. Its two-space, `standalone='no'`
layout is the same shape `OpenSrsEnvelope::pretty()` produces, and the template
is well-formed as long as the values are escaped. The failures come from the
transport, and each one leaves the hash mathematically correct while the request
is still rejected:

* **Send raw bytes.** In the HTTP Request node use Body Content Type `Raw` with
  `{{ $json.registerXmlBody }}`. A JSON body wraps the string in quotes and
  escapes the newlines, so the bytes OpenSRS verifies are not the bytes that were
  signed.
* **Do not set `Content-Length` yourself.** The HTTP node derives it from what it
  sends; a header computed separately can disagree as soon as the body changes.
  `Buffer.byteLength(body, 'utf8')` is the right value to log (registration data
  is multibyte: the same body is 968 characters but 970 bytes) - just not the
  right header to set.
* **Escape before interpolating.** A registrant value such as `Silva & Souza`
  makes the XML invalid (`xmlParseEntityRef: no name`); OpenSRS answers `465
  Invalid data` even though the signature matched, which looks like a signing
  bug. Escape `&`, `<`, `>` and `"` in every value.
* **Map the batch.** `$input.first()` signs the first item's body for every item;
  use `$input.all()`.
* **Do not leak the key or the body.** `...item` re-emits `opensrs_api_key`, and
  `registerXmlBody` contains registrant PII plus `reg_password`; both are kept in
  the n8n execution history and shown in the UI.
* `dns1/dns2.name-services.com` are eNom nameservers: correct only if that
  customer's DNS is actually hosted there.

To compare n8n with this repository, log `md5(body)` next to the signature in the
Code node (it is key-independent) and run the probe on the captured bytes:

```bash
docker exec domainsolutions php /var/www/html/bin/opensrs-probe.php \
  --sign-only --body-file=/tmp/register.xml --expect=<registerSignature>
```

Matching `body bytes` and `body md5` prove both clients signed the same request;
`--expect` then reports `MATCH` and exits `0`. A different `body md5` means the
request differs (layout or content), not the formula - re-sign the captured bytes
rather than comparing two hashes that cover different bodies.

## ENOM troubleshooting

ENOM authenticates every `interface.asp` call with `uid` + `pw`. An **API token
replaces the password in `pw`**; there is no separate token parameter. `uid` is
the account login ID, not the e-mail address.

```bash
php bin/enom-probe.php                    # CheckLogin, one GetDomains page, then the adapter
php bin/enom-probe.php --raw              # print both raw replies
php bin/enom-probe.php --check-ip         # ENOM can require this IP to be allowed
php bin/enom-probe.php --test             # same credentials against resellertest.enom.com
```

The probe prints the credential source (`ENOM_API_TOKEN` or `ENOM_PW`), masked,
and separates the three causes of "0 domains":

| Symptom | Meaning |
| --- | --- |
| `Login: False` / `ErrCount 1` | the credential pair is rejected: wrong `uid`, revoked token, or IP not allowed |
| `TotalDomainCount` > 0 but no `<domain>` nodes | the response shape changed, and the adapter would report 0 without an error |
| `TotalDomainCount` 0 | the account has no domains under the `I own` tab |

Tokens are created per user at <https://cp.enom.com/apitokens/>, can coexist, and
can be revoked individually, so a rotation only needs a new value in
`ENOM_API_TOKEN` and a container restart (`docker compose up -d`; `restart` keeps
the old environment). `ENOM_PW` stays supported for a password-only account; when
both are set the token wins.

## OpenProvider troubleshooting

```bash
php bin/openprovider-probe.php            # login, one list page, then the adapter
php bin/openprovider-probe.php --raw      # print both raw replies
```

The API answers `{code, data, desc}` and `GET /v1/domains` keeps the rows in
`data.results` with the count in `data.total`. Reading `data` as the list is the
mistake that produced an empty pool, so the probe prints `data.total`,
`data.results` and the adapter count:

| Symptom | Meaning |
| --- | --- |
| login `code` ≠ 0 or HTTP 401/403 | use an API user (Tools > API users), not the panel login |
| `code 392` on the list | the API user cannot read this domain set (permissions) |
| `data.total` > 0, `data.results` empty | the paging parameters or the envelope changed |
| `desc` mentions maintenance | OpenProvider is unavailable; retry later |

An empty `data.results` with `data.total` 0 is a valid empty account and is not
reported as an error.

## Error handling

Provider errors are sanitized before they are stored or shown: URLs are replaced
and credential-like key/value pairs are redacted. A provider HTTP 429 or 5xx is
retried by the HTTP client with a short backoff. The sync state table keeps the
last error for the UI.

## Scheduled sync

Configure **Settings > Automatic registrar sync**, then run the due-aware command
from cron every few minutes:

```cron
*/15 * * * * docker exec domainsolutions php /var/www/html/bin/registrars-sync.php --due
```

For example, an interval of `24` syncs at most once a day. Running the command
without `--due` forces an immediate sync. The UI shows last success, last error,
provider capability and beta status.
