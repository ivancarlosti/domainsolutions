# Toolbox

The toolbox gives an operator the everyday network checks — DNS records, DNSSEC,
WHOIS, RDAP and port reachability — from the browser, without a shell. Every
tool runs on the server, so the page is restricted to signed-in administrators
(`tools.php`, navigation entry **Toolbox**).

The image ships **no** `dig`, `host`, `whois`, `delv` or `nc` binaries. Each tool
is a pure-PHP implementation with the same purpose and a documented set of
limits, so the container stays small and `exec()` stays unnecessary.

## Tools

The tool names, usage lines and parameter descriptions come from the catalog that
is also served by `GET /api/v1/tools`, so they stay in English; the surrounding
page, labels and help texts follow the selected locale.

| Tool | Equivalent | What it answers |
| --- | --- | --- |
| `dig` | `dig NAME TYPE` | The records, TTLs and response status a resolver returns |
| `nslookup` | `nslookup NAME` | A/AAAA for a name, or the PTR name of an IP address |
| `delv` | `delv NAME` | Whether DNSSEC validates (AD flag reported by a validating DoH resolver) |
| `rdap` | `rdap DOMAIN\|IP\|AS` | Structured registration data, nameservers, DNSSEC and events |
| `whois` | `whois DOMAIN\|IP` | Port 43 text record, following IANA and registry referrals |
| `nc` | `nc HOST PORT` | Whether a TCP/UDP port answers, connect time and the first bytes |

### `dig`

| Parameter | Required | Notes |
| --- | --- | --- |
| `target` | yes | Domain name, `example.com` |
| `type` | no | `A` (default), `AAAA`, `CNAME`, `MX`, `NS`, `TXT`, `SOA`, `SRV`, `CAA`, `NAPTR`, `PTR`, `ANY` |

Queries go to the resolver configured in the container `/etc/resolv.conf`
(`SystemDnsResolver`). The output shows the status (`NOERROR`, `NXDOMAIN` when
the name does not exist, `NODATA` when it exists without records of the requested
type, `SERVFAIL` when the resolver fails), the answering server and one line per
record. SOA values contain all seven fields: origin, mail address, serial,
refresh, retry, expire and minimum TTL.

### `nslookup`

| Parameter | Required | Notes |
| --- | --- | --- |
| `target` | yes | Domain name or IP address; an IP performs a PTR reverse lookup |
| `type` | no | Optional record type; `A` and `AAAA` are queried when omitted |

Reverse lookups build the `in-addr.arpa` / `ip6.arpa` name from the address, so
IPv6 works the same way as IPv4.

### `delv`

| Parameter | Required | Notes |
| --- | --- | --- |
| `target` | yes | Domain name to validate |
| `type` | no | `A` (default), `AAAA`, `DS`, `DNSKEY`, … |

DNSSEC validation is delegated to a validating DNS-over-HTTPS resolver
(`DohDnsResolver`, Cloudflare by default). A record is reported as **protected**
when the resolver sets the `AD` flag, **insecure** when the zone is unsigned and
**bogus** when validation failed. Validated raw output includes the
`;; fully validated` marker. The toolbox cannot see the delegation chain
itself; the answer is only as trustworthy as the resolver.

### `rdap`

| Parameter | Required | Notes |
| --- | --- | --- |
| `target` | yes | Domain, IPv4/IPv6 address or AS number (`AS64500`) |

RDAP is JSON over HTTPS (bootstrap service `rdap.org`). Redirects are followed
only when they stay on HTTPS and do not point at a private address. The result
is flattened into registrar, nameservers, DNSSEC status, events and notices so it
can be read or exported without parsing the raw JSON.

External RDAP calls are bounded across the whole PHP-FPM pool. By default at
most two run at once, a request waits up to 500 ms for a slot and then returns
`rate_limited` (HTTP 429 over the API) instead of keeping a worker blocked, each
HTTP request times out after 8 seconds without retrying, and identical calls are
deduplicated and cached per URL for 300 seconds. These limits are editable under
**Settings > RDAP protection**.

### `whois`

| Parameter | Required | Notes |
| --- | --- | --- |
| `target` | yes | Domain name or IP address |
| `server` | no | Skip the IANA lookup and query this server directly, e.g. `whois.verisign-grs.com` |

The client asks `whois.iana.org` for the referral, then the registry, then the
registrar (at most three servers, eight seconds each) and returns the text record
plus the selected fields (registrar, dates, statuses, nameservers). The `raw`
output starts with `;;` summary lines; strip them when parsing the upstream
record. Response text is capped at 64 KB per server.

### `nc`

| Parameter | Required | Notes |
| --- | --- | --- |
| `host` | yes | Hostname or IP address |
| `port` | yes | 1–65535 |
| `protocol` | no | `tcp` (default) or `udp` |
| `family` | no | `any` (default), `ipv4` or `ipv6`; `any` prefers IPv4 when both resolve |
| `payload` | no | Text sent right after connecting (max 1024 bytes) |
| `read_bytes` | no | Banner bytes to read, 1–4096 (default 2048) |

Use `family: ipv6` for an IPv6-only probe; an address literal that does not match
the requested family is rejected before connecting. TCP reports the resolved
family, remote address, connect time and any banner the service sends first. UDP
has no handshake, so a silent result **does not** prove the port is closed; that
caveat is printed with the result. The default timeout is five seconds.

## Safety and limits

* **SSRF protection.** `nc`, `whois` and `rdap` refuse loopback (`127.0.0.0/8`,
  `::1`), the unspecified address, link-local (`169.254.0.0/16`, which includes
  cloud metadata at `169.254.169.254`) and `fe80::/10`. Private LAN ranges stay
  reachable on purpose, because internal DNS and mail servers are a common
  reason to open the toolbox.
* **Targets are validated before any socket opens.** Only lower-case DNS names
  up to 253 characters, IPv4/IPv6 literals, ports in range and the listed record
  types are accepted. DNS names may include underscores in any non-TLD label, so
  service records such as `_dmarc.example.com`, `_security.example.com` and
  `invalid._report._dmarc.example.com` work. Anything else fails with
  `invalid_target` or `invalid_request` and never reaches the network.
* **Bounded work.** Every network operation has a timeout and a byte cap, so a
  hostile or broken server cannot hang a request or exhaust memory. RDAP also
  uses a cross-process concurrency gate and short bounded queue, so a burst of
  slow upstream calls yields `429` backpressure instead of occupying every
  PHP-FPM worker.
* **No credentials leave the console.** The toolbox never sends the AWS or
  registrar credentials stored in the database.

## Results

Each run produces three views: a short summary (status, resolver, timing), the
structured data as JSON and the raw text output. The same data is available to
scripts via `POST /api/v1/tools/{tool}` — see [api.md](api.md).
