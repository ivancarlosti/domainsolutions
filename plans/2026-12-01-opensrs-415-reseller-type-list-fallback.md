# OpenSRS 415 on a reseller `type=list`: use `GET_DOMAINS_BY_EXPIREDATE`

- **Date:** 2026-12-01
- **Status:** Implemented
- **Supersedes:** the end-user-only conclusion in
  `plans/2026-12-01-opensrs-415-enduser-credential.md`
- **Scope:** `src/Registrar/OpenSrsRegistrar.php`,
  `src/Registrar/OpenSrsEnvelope.php`, `bin/opensrs-probe.php`,
  `tests/run.php`, `docs/registrars.md`

## Context

A live probe on `app-host`, same container and egress IP
(`203.0.113.10`), produced the pair below with `X-Username: reseller-user`:

- `--lookup --check-ip` -> `is_success 1`, `response_code 210`;
- default `GET DOMAIN type=list` -> `is_success 0`, `response_code 415`,
  `response_text Authentication Error.`, an empty `domain_list`, and
  `mwi_reset_password_allowed` = `0`.

The RCP for the same login (`manage.opensrs.com`, `reseller-user`) shows
**Account Settings > API settings** with a 112-character key and an
`allow 203.0.113.10/32` IP rule. That proves this is a reseller profile, so
the previous "the credential is an end-user one" explanation does not fit:
`LOOKUP` and `type=list` use the same username, key and IP, and the reply does
not carry an end-user marker. The `415` is scoped to the legacy `type=list`
command, which OpenSRS can resolve through the end-user/cookie path.

The official `get domain type=list` example also carries a top-level `domain`
attribute, which the adapter's compact request does not send. The reseller-level
alternative is `GET_DOMAINS_BY_EXPIREDATE`, which lists every domain in the
profile and returns `exp_domains` with `name`, `expiredate`, `f_auto_renew` and
`f_let_expire`.

## Goal

Stop treating `415` as proof of an end-user credential, give the operator a way
to distinguish the two cases, and make the sync work for a reseller profile
where `type=list` is rejected.

## Steps

1. Extend `OpenSrsEnvelope` with optional top-level items so the probe can emit
   the official `type=list` shape (`domain` next to `action`/`object`). The new
   argument defaults to `[]`, so existing bytes and signatures do not change.
2. Extend the probe:
   - `--expiredate` sends `GET_DOMAINS_BY_EXPIREDATE` over a wide date range;
   - `--top-domain=<domain>` adds the official top-level `domain`;
   - `--as-subreseller=<username>` adds `as_subreseller` for domains that
     belong to a sub-reseller;
   - parse `exp_domains` and print `total`/`exp_domains` in the summary;
   - rewrite the `415` hint and the `Next:` steps so a reseller RCP is not
     mistaken for an end-user credential.
3. Add a fallback in `OpenSrsRegistrar::fetchDomains()`: try `type=list` first
   (preserves accounts where it works); on a `415` retry with
   `GET_DOMAINS_BY_EXPIREDATE`; never retry `400`, `401` or `460`.
   Map `f_auto_renew`/`f_let_expire` (`Y`/`N`) alongside the existing
   `auto_renew`/`let_expire` (`1`/`0`) fields.
4. Test the envelope shape, the successful fallback, and the no-fallback path
   for `401`.
5. Correct `docs/registrars.md`: `415` has two cases (end-user credential, or a
   reseller hitting the legacy command path), and document the probe commands
   and the sub-reseller caveat.

## Risks

- The fallback only runs on `415`; a wrong key (`401`), unknown username
  (`400`) or missing headers (`460`) still fails immediately with the existing
  hint.
- `GET_DOMAINS_BY_EXPIREDATE` returns only the profile's domains. A parent
  reseller whose domains belong to a sub-reseller sees `exp_domains: 0`; the
  probe prints the `--as-subreseller=<username>` next step.
- The fallback lists domains by expiry date, so the range must stay wide
  enough for expired/redemption domains and long renewals; it keeps the
  existing -3650/+36500 day window.
- The legacy `type=list` remains the first request, so the change cannot alter
  behavior for accounts where it already succeeds.
