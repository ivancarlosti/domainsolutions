# DDNS entry form UX and approved-FQDN clarity

## Context

Creating a DDNS entry for `teste.dns.icc.gg` with the approved pattern
`dns.icc.gg` failed with "The FQDN is not covered by the approved FQDN patterns."
`ApprovedFqdn::matches()` treats a pattern without a wildcard as exact-only, so
only the literal host `dns.icc.gg` is approved. The error message did not show
which patterns were configured, the form placeholder was rendered from the raw
pattern (producing `host.*.dns.icc.gg` for wildcard configurations), the help
text still mentioned a legacy password migration, and the "Add DDNS entry" grid
misaligned the DDNS password field because a help paragraph inside one cell was
bottom-aligned against the other fields.

## Goal

* Explain approval failures with the offending hostname and the configured
  patterns.
* Show a valid example hostname in the form placeholder, derived from the
  approved patterns.
* Keep the add-entry form aligned and readable, with hints under their fields.
* Remove the migration sentence from the password help.
* Document wildcard versus exact-only pattern behaviour.

## Steps

1. `src/Ddns/ApprovedFqdn.php` - add `exampleHostname()` returning `host.<base>`
   for the first valid wildcard, otherwise the first valid exact pattern.
2. `src/Ddns/DdnsService.php` - include the FQDN and the configured patterns in
   the `createEntry()` and `updateEntry()` runtime exceptions.
3. `public/manage_ddns.php` - use the derived placeholder, add `.field-hint`
   paragraphs (approved patterns, password length, TTL range), add an optional
   description placeholder, and drop the duplicated pattern line below the form.
4. `public/style.css` - `.grid-form` cells become flex columns with
   `align-items: start`, `.form-actions` spans a full row, `.field-hint` is
   muted small text, and `.grid-form` collapses to one column on small screens.
5. `locales/*.json` (7 catalogs) - shorten `ddns.password_help`, add
   `ddns.fqdn_help`, `ddns.ttl_help`, `ddns.description_optional`, and clarify
   `aws.approved_help`.
6. `tests/run.php` - cover exact-only vs wildcard for `*.dns.icc.gg` and the new
   `exampleHostname()` helper.
7. `docs/ddns.md`, `docs/testing.md` - document the semantics and the new tests.

## Risks

* `.grid-form` is also used by the SMTP form in `public/settings.php`; the save
  button now renders on its own full-width row there too. Verified by reading the
  markup, no template changes required.
* Changing the exception text is user-visible, but nothing parses the message.
* Wildcard patterns never match the apex, which can surprise users; the new hint
  and docs state it explicitly.
* Locale files must stay key-complete; `tests/run.php` validates key and
  placeholder parity for every catalog.
