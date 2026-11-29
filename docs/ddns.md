# DDNS

## Endpoint

```text
GET /update.php?hostname=HOSTNAME&myip=IP
Authorization: Basic base64(FQDN:DDNS_PASSWORD)
```

Most routers accept the credentials in the URL:

```text
https://[FQDN]:[PASSWORD]@domains.example.com/update.php?hostname=[FQDN]&myip=[IP]
```

The basic-auth username is accepted for compatibility. Authentication uses the
`hostname` query parameter and the per-entry DDNS password.

## Response codes

| Code | HTTP | Meaning |
| --- | --- | --- |
| `good` | 200 | Record updated |
| `nochg` | 200 | Address unchanged; `last_seen_at` refreshed |
| `badauth` | 401 | Unknown/disabled hostname or bad password |
| `notfqdn` | 400 | Invalid hostname |
| `dnserror` | 502 | Invalid IP, provider failure or configuration problem |
| `abuse` | 429 | Too many failed attempts from this IP |

Unknown hostnames and wrong passwords both return `badauth` to avoid hostname
enumeration.

## Record types

Each entry is `A` or `AAAA`:

* `A` accepts IPv4 only.
* `AAAA` accepts IPv6 only.
* A mismatched IP version returns `dnserror` and does not change Route 53.
* `last_ip` stores the current address; `last_ipv4` is kept for A records.

## Approved FQDNs

A hostname is accepted only when it matches the credential configuration:

* exact hostname: `ddns.example.com`
* wildcard: `*.home.example.com` (one or more labels below the base)

A pattern without a wildcard is exact-only. `dns.icc.gg` approves that single
hostname, so `teste.dns.icc.gg` is rejected. Use `*.dns.icc.gg` to approve every
hostname *below* `dns.icc.gg`, or list both patterns when the base hostname is
also needed:

```text
dns.icc.gg, *.dns.icc.gg
```

A wildcard matches one or more labels (`a.dns.icc.gg`, `a.b.dns.icc.gg`) but
never the base itself, and it never matches a look-alike such as
`evildns.icc.gg`.

Patterns are comma/space separated. An empty pattern list denies every DDNS
request. The same check is enforced when creating or updating entries in the UI,
and the DDNS form shows the configured patterns under the hostname field.

## Credentials and migration

* New entries store `password_hash` (bcrypt) and never store plaintext.
* Existing `ddns_password` values are hashed by migration `002_ddns_security`,
  then set to `NULL`.
* The UI never displays the password; it can only be reset.
* Minimum length for a new/reset DDNS password is 8 characters.

## Silent-client detection

`last_seen_at` changes on every authenticated `good` or `nochg` response.
`last_update` changes only when the DNS record actually changes. This means
`nochg` heartbeats keep a client healthy while still allowing the system to see
when the address last changed.

`last_update` no longer has `ON UPDATE CURRENT_TIMESTAMP`; a migration removes
that behaviour from upgraded databases.

## Rate limiting

Failed DDNS attempts are recorded per client IP. After 10 failures in 15 minutes
(default) the endpoint returns HTTP 429 `abuse`. A successful authentication
clears the failures for that IP.

## Router examples

TP-Link Omada:

```text
https://[USERNAME]:[PASSWORD]@subdomain.example.com/update.php?hostname=[DOMAIN]&myip=[IP]
```

UniFi Cloud Gateway:

```text
subdomain.example.com/update.php?hostname=%h&myip=%i
```

## Logs

Every successful update, manual change and DNS failure is written to `ddns_logs`
with the FQDN, action, client IP, details and UTC timestamp. Logs are visible in
**Logs** and are pruned by `bin/maintenance.php`, never by a web request.

## DNS provider

DDNS uses the AWS Route 53 credentials and hosted zone configured in **AWS
credentials**. The connection test uses `ListResourceRecordSets` on the configured
zone, so the IAM policy must allow it.
