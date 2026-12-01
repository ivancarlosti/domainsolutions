# ENOM: API token support and the GetDomains response shape

- **Date:** 2026-11-30
- **Status:** Implemented
- **Scope:** `src/Registrar/EnomRegistrar.php`, `dbconfig.php`,
  `docker/.env.example`, `public/settings.php`, `bin/enom-probe.php`,
  `docs/registrars.md`, `docs/configuration.md`, `README.md`, `tests/run.php`,
  `tests/fixtures/enom_getdomains.xml`

## Context

ENOM asks every reseller to authenticate with `uid` + `pw`, so a user who only
has an API token believes the integration cannot work. Enom's API tokens are
not a second scheme: a token replaces the password in the `pw` parameter and
`uid` stays the account login ID. The official `CheckLogin` example shows it
(`...&uid={YourAccountID}&pw={YourApiToken}`) and the token page states that you
"simply replace the password with the API token". Tokens are created per user at
`https://cp.enom.com/apitokens/`, several can exist, and each one can be revoked
individually.

The adapter already posts `pw=ENOM_PW`, so a token works today - but the name
`ENOM_PW` and the settings card (`ENOM_UID, ENOM_PW`) imply a password is
required and nothing says otherwise.

While reviewing that, the `GetDomains` parser turned out to match an XML shape
Enom does not return. The documented response is:

```xml
<GetDomains>
 <domain-list type="Registered">
  <domain>
   <DomainNameID>340691704</DomainNameID>
   <sld>example</sld>
   <tld>com</tld>
   <ns-status>YES</ns-status>
   <expiration-date>7/7/2027</expiration-date>
   <auto-renew>No</auto-renew>
  </domain>
 </domain-list>
 <EndPosition>25</EndPosition>
 <NextRecords>26</NextRecords>
 <StartPosition>1</StartPosition>
 <DomainCount>3084</DomainCount>
 <TotalDomainCount>3084</TotalDomainCount>
</GetDomains>
```

`EnomRegistrar` selected `//Domain` (lowercase `<domain>`), read
`DomainName`/`ExpirationDate`/`AutoRenew` (hyphenated in the response), never
sent `Display`/`Start` (server default is 25) and ignored `TotalDomainCount` and
`NextRecords`. Even with the node name fixed, only the first 25 domains would
ever sync. `ErrCount` was handled, but "0 domains, no error" was the result of
the mismatch, and the fixture (`<Domains><Domain><ExpirationDate>`) was invented,
so the suite stayed green.

## Goal

Accept an API token explicitly (`ENOM_API_TOKEN`, legacy `ENOM_PW` still read),
parse the documented `GetDomains` payload, follow pagination, report provider
errors with an actionable hint, and expose the real capability set.

## Steps

1. `dbconfig.php`: define `ENOM_API_TOKEN` next to `ENOM_PW`; keep
   `ENOM_API_URL` unchanged (`https://reseller.enom.com/interface.asp`).
2. `EnomRegistrar` credentials: `credential()` returns the trimmed
   `ENOM_API_TOKEN` when set, otherwise the trimmed `ENOM_PW`; `configured()`
   requires `ENOM_UID` + a credential; `account()` returns the trimmed UID.
   Empty-string-first ordering keeps existing installs working unchanged.
3. `fetchDomains()`: send `Tab=IOwn`, `Display=100`, `Start` and `OrderBy=SLD`
   explicitly; page until an empty page, an empty `NextRecords`, or
   `Start > TotalDomainCount` (fallback `DomainCount`), capped at 50 pages.
4. Parse `//domain | //Domain` (tolerant where casing differs): name from
   `sld` + `tld` (fallback `DomainName`), id from `DomainNameID` (fallback
   `DomainID`/`ID`), `expiration-date` (fallback `ExpirationDate`), `auto-renew`
   (fallback `AutoRenew`), `lockstatus` when present. Status stays derived from
   expiry because `GetDomains` has no status field.
5. `ErrCount > 0` raises `RegistrarException` with `Err1`, plus a hint pointing
   at `ENOM_UID`/`ENOM_API_TOKEN` and the token page when the text mentions
   login, password, token or authentication.
6. `capabilities()`: auto-renew becomes available (the response carries
   `auto-renew`); lock and nameservers stay unavailable for `GetDomains`.
7. Fixture rewritten to the documented shape (current + expired domain,
   `sld`/`tld`, `M/D/YYYY` expiry, `auto-renew` No/Yes); tests cover mapping,
   request parameters, two-page pagination, invalid login and an empty list.
8. `bin/enom-probe.php`: `CheckLogin` with the token in `pw`, then
   `GetDomains&Display=1`, then `EnomRegistrar::fetchDomains()`; prints masked
   credentials, whitespace/quote warnings, `ErrCount`/`Err1`, totals and node
   names, and distinguishes auth failure from a parser mismatch from a genuinely
   empty account. `--raw`, `--endpoint=`, `--test`; exit `0` ok, `1` failure.
9. Docs: `docker/.env.example`, `public/settings.php`, `docs/configuration.md`,
   `docs/registrars.md` (provider note + troubleshooting) and the `README.md`
   capability row.

## Risks

- Enom's legacy parameter table lists `PW` with a 20-character limit; tokens are
  longer and Enom's own examples pass them in `pw`. If `interface.asp` ever
  truncates, the probe surfaces the auth error instead of an empty list.
- Accounts may still need IP allow-listing; the probe prints the egress IP on
  request (`--check-ip`) and lists proxy variables, which change that IP.
- Tolerant `//domain | //Domain` parsing keeps a server-side casing change from
  silently zeroing the list, but it does not invent status/lock data the API does
  not return, so those columns stay empty.
- Pagination adds one request per 100 domains; a 3000-domain portfolio means 30
  calls per sync, bounded by the existing `REGISTRAR_TIMEOUT`.
