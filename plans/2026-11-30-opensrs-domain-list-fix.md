# OpenSRS sync returned zero domains

- **Date:** 2026-11-30
- **Status:** Implemented
- **Scope:** `src/Registrar/OpenSrsRegistrar.php`, `dbconfig.php`,
  `docker/.env.example`, `bin/opensrs-probe.php`, `docs/registrars.md`,
  `docs/configuration.md`, `README.md`, `tests/run.php`,
  `tests/fixtures/opensrs_domains.xml`

## Context

The reseller panel listed 3 domains, but a registrar sync always reported
`opensrs ok: 0 domains`. The adapter sent `action=GET_DOMAINS_LIST`, which is not
an XCP command: `GET DOMAIN` takes the list mode in the `attributes` map
(`type=list`). The request also authenticated with an `X-API-Key` header, while
XCP expects `X-Username` plus `X-Signature`
(`md5(md5(body . api_key) . api_key)`). Because OpenSRS answers failures with
HTTP 200 and `is_success=0`, the adapter silently produced an empty list, and
the default endpoint pointed at the test environment (`horizon.opensrs.net`),
which never holds live domains.

## Goal

Return every domain in the profile with the fields the panel exposes
(expiry, auto-renew, lock, let-expire), surface API failures as errors, and
default to the live RWI endpoint.

## Steps

1. Replace `call('GET_DOMAINS_LIST', ...)` with a signed `request()` that sends
   `action=GET`, `object=DOMAIN`, `attributes.type=list`, `limit=100`,
   `page` (0-based), `min_to_expiry=-3650` and `max_to_expiry=36500` (the range
   is required by `type=list`; negative values cover grace-period domains).
2. Follow `remainder=1` across pages, cap at `MAX_PAGES=100`, and union
   `domain_list` with `ext_results` (keyed `0 => [domain => details]`) so each
   domain keeps its returned details.
3. Throw `RegistrarException` from `assertSuccess()` when `is_success` is not
   `1` or `response.stat` is `error`, including `response_code`/`response_text`.
4. Map `expiredate`, `auto_renew`, `let_expire`, `lock_state` and derive status
   from the expiry date (the list type returns no status field).
5. Advertise no nameserver capability, since `type=list` has no nameserver data.
6. Default `OPENSRS_API_URL` to `https://rr-n1-tor.opensrs.net:55443` and
   document the IP whitelisting requirement.
7. Rewrite the fixture to the documented `get`/`type=list` envelope and add
   regression tests for parsing, request shape/signature, pagination and error
   surfacing.

## Risks

- A reseller IP that is not whitelisted on the live host is rejected; the error
  is now visible instead of an empty list.
- `type=list` omits nameservers and status, so those columns stay empty and the
  status is derived from expiry.
- Domains deleted during or after redemption are not returned by OpenSRS.
- The wide expiry window includes already-expired domains, which are stored as
  `expired` and trigger the existing expiry alerts.

## Follow-up: 415 "Authentication Error" on the live host

OpenSRS answers HTTP 200 for failures and authenticates in an `AUTHENTICATE`
step before running the command. The symptom first reported was `415`, which the
official response-code table defines as *registrant* (end-user) authentication
("Invalid Password supplied"), i.e. the credential resolved outside the reseller
namespace; a rejected reseller signature is `401`, a missing header `460` and an
unknown reseller `400`. `bin/opensrs-probe.php` was added to make that visible:

* prints the exact body and headers that get signed, the raw reply and a hint
  per `response_code`, without ever printing the API key;
* `--lookup` isolates the credential step from the `type=list` payload;
* `--endpoint=` reruns the same payload against the test host, which tells a
  test-environment key apart from a live one.

End-user credentials are trimmed before signing because a stray space or CRLF
in `.env` changes the signature and produces the same 415.

### Measured reply matrix (live `rr-n1-tor` and test `horizon`, 2026-11-30)

| Request | Code | Text |
| --- | --- | --- |
| `X-Username: reseller-user` + wrong key | 401 | `Authentication Failed` |
| `X-Username: reseller@example.com` + key | 400 | `Could not get credentials for reseller reseller@example.com.` |
| `X-Username: reseller-user ` (trailing space) | 400 | `Could not get credentials for reseller reseller-user .` |
| signature computed over other bytes / uppercase key | 401 | `Authentication Failed` |
| `X-API-Key` only, no `X-Username` | 460 | `Missing X-Username: header` |
| `X-Username` only, no `X-Signature` | 460 | `Missing X-Signature: header` |

So a known reseller with a rejected signature is **401**, an unknown username is
**400**, and **415** means OpenSRS resolved the credential to an end-user
(registrant) account - an email, a sub-user or a domain-customer login. Both
hosts answer identically, which rules out "wrong environment" as the only cause.

### Reverse proxy / egress

The API call is outbound, so a reverse proxy in front of the app (nginx, Traefik,
caddy) cannot affect it. What does matter:

* the public IP the container egresses from must be in Account Settings > IP
  Access Rules on the live host - `--check-ip` prints it (`api.ipify.org`);
* a forward proxy exported through `HTTPS_PROXY`/`ALL_PROXY` is honoured by
  libcurl, changes that source IP and can drop the `X-Username`/`X-Signature`
  headers, so the probe now lists those variables (credentials masked);
* `docker compose restart` keeps the old environment: after editing `docker/.env`
  the container has to be recreated with `docker compose up -d`.

## Follow-up: is the plain key hashed by the adapter? (2026-11-30)

Yes, and it was already the case: the OpenSRS quick-start signs with
`md5(md5($xml . $api_key) . $api_key)`, which is what
`OpenSrsRegistrar::request()` computes over the exact body it POSTs.
`.env` therefore holds the **plain** key (`OPENSRS_API_KEY`, or
`OPENSRS_API_KEY_FILE`); storing a pre-computed digest there would fail, because
the hash covers each request's bytes. What was missing was a way to *prove* that
from the outside.

Steps:

1. `bin/opensrs-probe.php --sign-only` prints `body bytes`,
   `md5(body + api_key)` and the resulting `X-Signature` and sends nothing;
   `--body-out=path` writes those exact bytes (a shell copy appends a newline and
   changes every digest) and `--body-file=path` signs - and, without
   `--sign-only`, posts - bytes captured from another client. That makes a PHP
   signature diffable 1:1 against a client that works, without printing the key.
2. `tests/run.php` pins the documented MD5 self-test
   (`md5('ConnecttoOpenSRSviaSSL') = e787cc1d1951dfec4827cede7b1a0933`) plus a
   frozen `body md5` (`42e4631891da370f83bb7d5bc8593168`) and `X-Signature`
   (`5b8bc140187c88f428844f7e1fbf0433`) for the `type=list` payload. The suite now
   runs with a padded `OPENSRS_USERNAME`/`OPENSRS_API_KEY`, so the vector also
   proves credentials are trimmed before signing. The previous assertion
   recomputed the same expression as the implementation and could not catch a
   change in either.
3. `docs/registrars.md` gained a `Signature` section (plain key in `.env`,
   per-request hashing, the documented gotchas: extra NULL/CRLF, uppercase hex,
   re-indented body) and the official wording for `410`/`415`.

Risks:

- `md5(body + key)` is derived key material: it is printed only by
  `--sign-only`, never by the default probe output or the sync.
- A signature is body-specific, so `limit`, `page` or attribute order changes it;
  docs and tickets must not quote a "known good signature" for other bytes.
- `--body-file` sends whatever the file contains: it is a debugging aid, not a
  path for production traffic.

## Confirmation against an independent client (2026-11-30)

A reported-working n8n workflow signs with the identical expression,
`md5(md5(xmlBody + apiKey) + apiKey)`, and its pinned output for an `a.nu`
`LOOKUP` is `X-Signature aa290fdc62ad068c25fafc250e73c5e9` over a 521-byte,
pretty-printed envelope (two-space indent, single-quoted declaration/DOCTYPE,
`standalone='no'`, body `md5 e262ac1c9c75b7bc1caed2b60d2d1e1e`).

Recomputing that envelope with Node reproduced `aa290fdc...` byte for byte, so
the algorithm in `OpenSrsRegistrar` is **not** the problem. The adapter's compact
`LOOKUP` body is 381 bytes and therefore hashes to a different, equally valid
signature: OpenSRS verifies `X-Signature` against the bytes of the request it
received, not against a canonical serialization. Comparing a hash from one
layout with a hash from another proves nothing; only re-signing the *same* bytes
(`--sign-only --body-file=`) compares the algorithm.

`tests/run.php` now freezes the pretty-printed shape as well, with a placeholder
key (no real key is stored), together with the variants that must diverge: one
MD5 round, `md5(body)` only, uppercase first digest, appended newline and extra
indentation.

The same account therefore has several correct signatures, one per body:

| body | bytes | signature (same key) |
|---|---|---|
| pretty `LOOKUP a.nu` (reference client) | 521 | `aa290fdc62ad068c25fafc250e73c5e9` |
| compact `LOOKUP a.nu` (adapter format) | 381 | different, also valid |
| compact `GET type=list` (probe default / sync) | 505 | `f8a7f9b82eee90cb69d56285861189dd` |

The last value was reported as "the PHP signature" and looked wrong only because
it was compared with the first: both are `md5(md5(body . key) . key)` over
different bytes. `bin/opensrs-probe.php --lookup=a.nu --pretty --sign-only` now
emits the 521-byte layout, so it reproduces `aa290fdc...` directly with the real
key, and `--pretty` is documented as a layout switch rather than a fix.

## Register-side audit of the n8n `SW_REGISTER` workflow (2026-11-30)

The same workflow that produced the working `LOOKUP` also builds and signs a
domain registration. Its Code node uses `md5(md5(xmlBody + apiKey) + apiKey)`
with `digest('hex')`, so the formula is the same one the adapter implements.
Verified rather than assumed:

- The template (nested `contact_set` / `nameserver_list`, eNom-style DNS names)
  parses as well-formed XML with representative data: 2384 bytes in the probe's
  layout.
- Signing that exact string in Node and in PHP produced identical values, with
  multibyte data in the payload: 568 bytes, `first md5 2822daac…`,
  `X-Signature edad3b39…` on both sides. UTF-8 handling matches, so
  `Buffer.byteLength(body, 'utf8')` is the correct byte count (the same body is
  968 characters but 970 bytes once `São Paulo` is present).

Hazards found around the hash, all of which keep the math correct while the
request still fails:

1. **Body re-encoding.** A JSON body type wraps the XML in quotes and escapes
   newlines, so the posted bytes differ from the signed ones. The HTTP Request
   node must use Body Content Type `Raw`.
2. **Manual `Content-Length`.** The node computes it from what it sends; a header
   built from `registerContentLength` can disagree and truncate the body.
3. **Unescaped values.** `Silva & Souza` makes the envelope invalid
   (`xmlParseEntityRef: no name`), which OpenSRS answers as `465 Invalid data`.
   The signature still matches, so this is easily misread as a signing bug.
4. **`$input.first()`** applies the first item's body to every item of a batch.
5. **Sensitive output.** `...item` re-emits `opensrs_api_key`, and
   `registerXmlBody` carries registrant PII and a hardcoded `reg_password`; both
   persist in the execution history.
6. **Nameservers.** `dns1/dns2.name-services.com` belong to eNom, not OpenSRS.

Follow-up implemented with this audit:

- `bin/opensrs-probe.php --expect=<hex>`: prints `expected … (MATCH|MISMATCH)`,
  exits `0`/`1`, and refuses to POST when a real send was requested and the
  computed signature differs. This makes the "same bytes?" comparison scriptable
  instead of visual.
- `docs/registrars.md`: new `Registering from n8n (SW_REGISTER)` subsection with
  the transport rules, the escaping rule and the `md5(body)` ↔ `--body-file`
  verification loop.

Risks:

- `md5(body)` is key-independent and safe to log, but `registerXmlBody` is not:
  it contains registrant data and the registry password, so it must not be pasted
  into tickets or docs.
- `--expect` compares a signature this tool computed with a value supplied by the
  caller; it proves the bytes and key agree, not that OpenSRS accepted them. A
  `401`/`415` after a `MATCH` is still a credential-resolution problem.

