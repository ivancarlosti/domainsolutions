# OpenSRS sync returned zero domains

- **Date:** 2026-11-30
- **Status:** Implemented
- **Scope:** `src/Registrar/OpenSrsRegistrar.php`, `dbconfig.php`,
  `docker/.env.example`, `docs/registrars.md`, `docs/configuration.md`,
  `README.md`, `tests/run.php`, `tests/fixtures/opensrs_domains.xml`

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
step before running the command, so a rejected signature surfaces as code 415
(registrant/end-user) while a missing header is 460 and an unknown reseller is
400. `bin/opensrs-probe.php` was added to make that visible:

* prints the exact body and headers that get signed, the raw reply and a hint
  per `response_code`, without ever printing the API key;
* `--lookup` isolates the credential step from the `type=list` payload;
* `--endpoint=` reruns the same payload against the test host, which tells a
  test-environment key apart from a live one.

End-user credentials are trimmed before signing because a stray space or CRLF
in `.env` changes the signature and produces the same 415.
