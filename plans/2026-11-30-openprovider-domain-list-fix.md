# OpenProvider sync returned zero domains

- **Date:** 2026-11-30
- **Status:** Implemented
- **Scope:** `src/Registrar/OpenProviderRegistrar.php`, `bin/openprovider-probe.php`,
  `docs/registrars.md`, `docs/configuration.md`, `README.md`, `tests/run.php`,
  `tests/fixtures/openprovider_domains.json`

## Context

A sync reported `openprovider ok: 0 domains` while the OpenProvider control panel
listed domains. The adapter read `$json['data']` as the list, but
`GET /v1/domains` answers with an envelope:

```json
{ "code": 0, "data": { "total": 2, "results": [ { "id": 1, "domain": { "name": "example", "extension": "com" }, ... } ] }, "desc": "" }
```

so the loop iterated the `data` map, skipped every non-array value (`total`), and
returned an empty list. Failures were as silent: HTTP 200 with `code: 392`
("Domain not found" / permission), `code: 0` maintenance payloads and HTTP 403
bodies were all treated as a successful empty page. Field names were also
guessed (`expiration_date`, `auto_renew`, `is_locked`, `nameservers`), none of
which the API returns - it uses `registry_expiration_date`, `autorenew`,
`is_locked`-equivalent registry status arrays, `name_servers` and
`status` codes such as `ACT`/`PEN`. The fixture mirrored the guesses, so the
suite passed.

## Goal

Read the documented envelope, page it by `offset`/`limit`, raise provider errors
instead of returning an empty list, map the documented fields, and add a probe
that tells "no domains" apart from "wrong envelope" and "rejected credentials".

## Steps

1. `fetchDomains()` reads `data.results` and `data.total`; pages by
   `offset += count(results)` until the total is reached, a short page arrives,
   or the 50-page cap is hit.
2. `assertSuccess()` raises `RegistrarException` when `code !== 0`, when `desc`
   reports maintenance, or when an HTTP body is not the expected envelope
   (`AbstractRegistrar::send()` already handles HTTP >= 400).
3. Credentials trimmed in `account()`/`configured()`/login payload; the login
   response may put the token at `data.token` or `token`.
4. Field mapping: `domain.name` + `domain.extension`, `id`, `status` (`ACT`,
   `PEN`, `REQ`, `PRE`, `REJ` and full words), `registry_expiration_date`
   (fallback `expiration_date`), `renewal_date`, `autorenew`, `is_locked` /
   `locked`, `name_servers` / `nameservers`, `renewal_mode`, and
   `registry_statuses`.
5. Fixture rewritten to the documented envelope with two domains; tests cover
   mapping, envelope/total pagination, `code: 392`, HTTP 403 with `desc`,
   maintenance `desc`, empty-but-successful and trimmed credentials.
6. `bin/openprovider-probe.php`: login, `GET /v1/domains?limit=1&offset=0`, then
   the adapter count; prints `code`/`desc`/`total`, masked username, and a
   verdict. `--raw`, `--endpoint=`; exit `0` ok, `1` failure.
7. Docs: `docs/registrars.md` provider note and troubleshooting section,
   `docs/configuration.md` variables and probe line, `README.md` where relevant.

## Risks

- Tokens expire; the adapter logs in per sync run and caches the token in memory
  only, so no stale-token handling is needed.
- `total` is authoritative but a page can shrink between calls; the loop trusts
  `count(results)` for the offset and stops when it reaches the last page.
- OpenProvider spends API quota per request; 100 per page keeps a 1000-domain
  portfolio at 11 calls.
- Registry status arrays are preserved verbatim, so the panel keeps showing the
  provider wording while `status` is normalized.
