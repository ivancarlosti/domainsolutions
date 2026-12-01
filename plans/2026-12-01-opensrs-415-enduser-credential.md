# OpenSRS answers 415 while LOOKUP succeeds

> **Superseded:** the end-user-only conclusion below was contradicted by a live
> probe on a profile whose RCP shows **Account Settings > API settings** with a
> matching key and IP rule. See
> `plans/2026-12-01-opensrs-415-reseller-type-list-fallback.md` for the reseller
> case and the `GET_DOMAINS_BY_EXPIREDATE` fallback. The measurements and the
> `LOOKUP`-does-not-prove-reseller-scope point remain valid.

- **Date:** 2026-12-01
- **Status:** Superseded
- **Scope:** `docs/registrars.md`, `bin/opensrs-probe.php`

## Context

A live deployment reported this exact pair from `bin/opensrs-probe.php` on the
live host, from the same container and IP (`203.0.113.10`):

- `--lookup --check-ip` → `is_success 1`, `response_code 210`
  (`Domain available`), 403-byte signed body, `X-Username: reseller-user`;
- the default payload (`GET DOMAIN type=list`, 505 bytes) →
  `is_success 0`, `response_code 415`, `response_text Authentication Error.`;

`docker compose` had just been recreated, no proxy variables were set, and the
sign-only run reproduced the frozen `type=list` signature
(`f8a7f9b82eee90cb69d56285861189dd`), i.e. the same value the adapter and the
working n8n client produce for those bytes. So the signature, the body and the
transport were all fine, yet `docs/registrars.md` told the operator that a
successful `LOOKUP` proves "username, signature, TLS and the IP allow-list are
correct, so only the `type=list` payload can be at fault" - which points at the
wrong thing and leaves no next step.

## Goal

Establish what a successful `LOOKUP` really proves, document that a credential
can authenticate and still be refused for `type=list`, and give the operator the
one action that fixes it (copy the reseller key from the RCP API settings tab).
No adapter change: the code already sends the correct signed request.

## Steps

1. Reproduce the authentication order against both hosts with made-up
   credentials (no real key involved):
   - unknown username → `400 Could not get credentials for reseller X`;
   - known username + zero digest → `401 Authentication Failed`;
   - known username + no `X-Signature` → `460 Missing X-Signature: header`.
   The same three answers come back for `LOOKUP` and for `type=list`, so
   `LOOKUP` **does** verify the digest; a 210 therefore proves the username and
   key belong together.
2. Conclude that `415` is a *scope* rejection: `LOOKUP` is open to end-user
   (registrant) logins, `GET DOMAIN type=list` is reseller-only. The reply
   carries the end-user marker `mwi_reset_password_allowed`, matching the
   official wording of `415` ("Registrant (end-user) authentication error").
3. Document it: new `### LOOKUP succeeds but type=list returns 415` section with
   the scope table, the measured matrix, the RCP path
   (Account Settings > gear icon > API settings tab, then IP Access Rules), the
   `docker compose up -d` requirement and the `registrars-sync.php --provider=opensrs`
   check; link it from the `415` row and from checklist item 2.
4. Correct checklist item 2 so it no longer claims `LOOKUP` proves the IP
   allow-list or the reseller scope.
5. Correct the probe's own advice: the `415` hint and the `Next:` step 1 now say
   that a 210 `LOOKUP` plus a 415 `type=list` means an end-user credential.

## Risks

- The wording must not be read as "re-copy the key": a mangled key fails
  `LOOKUP` as well (`401`), so the section says explicitly that only a
  *different* credential fixes this.
- `415` and `410` are easy to confuse; the new text keeps `410` as the
  reseller-side variant.
- The measurement used a deliberately invalid digest on a real username, so the
  section states the order of checks (username, then digest, then scope) rather
  than quoting values as a reusable vector.
- Accounts whose domains belong to a reseller profile they do not control cannot
  reach `type=list` at all; the section says so instead of implying a config
  tweak will work.
