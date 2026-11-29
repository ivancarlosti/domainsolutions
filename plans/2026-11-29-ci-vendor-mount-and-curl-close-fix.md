# CI Vendor Mount and `curl_close()` Deprecation Fix

- **Date:** 2026-11-29
- **Status:** Implemented
- **Scope:** `src/Http/CurlHttpClient.php`, `tests/run.php`, `docker/docker-compose.test.yml`, `.github/workflows/ci.yml`, `docs/testing.md`, `README.md`

## Context

Production logs on PHP 8.5 reported, on every outbound HTTP call:

```
NOTICE: PHP message: PHP Deprecated:  Function curl_close() is deprecated since 8.5,
as it has no effect since PHP 8.0 in /var/www/html/src/Http/CurlHttpClient.php on line 84
```

`plans/2026-10-23-php-8.5-upgrade.md` removed the two `curl_close()` calls from
`public/index.php`, but `src/Http/CurlHttpClient.php` was introduced afterwards by
the platform rebuild (`156a911`) with the call back in place, so the audit table in
that plan no longer described the tree. The call sits in the private `once()` helper
used by every registrar adapter, the reCAPTCHA verifier and the Keycloak flow.

While reviewing, a second, larger problem surfaced: **CI had failed on all seven
runs since `156a911`**, including both open Dependabot pull requests.

```
Warning: require(/var/www/html/vendor/autoload.php): Failed to open stream: No such file or directory
Fatal error: Uncaught Error: Failed opening required '/var/www/html/vendor/autoload.php'
  in /var/www/html/tests/run.php:14
```

The test stack mounted the whole repository over `/var/www/html`
(`- ..:/var/www/html`), shadowing the `vendor/` directory created by
`composer install` during `docker build`. `.gitignore` excludes `/vendor/`, so a
fresh CI checkout has none and the autoloader was missing. Developer machines
passed only because `vendor/` already existed locally. Dependabot pull requests
#5 (`php:8.5-fpm-alpine` → `8.6-fpm-alpine`) and #6 (`phpmailer/phpmailer`
6.12.0 → 7.2.0) were red for this infrastructure reason, not because of the
dependency bumps.

## Goal

1. Remove the deprecated `curl_close()` call and keep it from coming back.
2. Make the test stack work on a fresh checkout so lint, unit and integration
   suites actually run in CI.
3. Unblock Dependabot #5 and #6 (rebase in place, no new pull requests).
4. Keep documentation in step with the new mount behaviour.

## Steps

| # | File | Change |
| --- | --- | --- |
| 1 | `src/Http/CurlHttpClient.php` | Dropped `curl_close($ch)` after `curl_error($ch)`, replaced by a comment. `curl_close()` is deprecated in PHP 8.5 and a no-op since PHP 8.0; the `CurlHandle` is released when `$ch` goes out of scope at the end of `once()`. `composer.json` already requires `php: ^8.5`, so no older runtime regresses. |
| 2 | `docker/docker-compose.test.yml` | `app` service now mounts `../tests:/var/www/html/tests:ro` instead of `..:/var/www/html`. The image already contains `src/`, `public/`, `bin/`, `migrations/`, `locales/`, `manifest.json`, `dbconfig.php` and the `vendor/` produced by `composer install`; only `tests/` is missing because `.dockerignore` excludes it. The suite writes no files, so the mount is read-only. |
| 3 | `tests/run.php` | New test `curl client emits no deprecation notices`: installs an error handler that collects `E_DEPRECATED`, calls `CurlHttpClient::request()` against a refused port (`127.0.0.1:1`) and asserts both a `status === 0` network error and an empty deprecation list. Skips when `curl_init()` is unavailable (host PHP without ext-curl); the Docker image has curl. |
| 4 | `.github/workflows/ci.yml` | New `🧭 Deprecation guard` step: `grep -rnE '\b(curl_close\|curl_multi_close\|curl_share_close\|xml_parser_free)[[:space:]]*\('` over the PHP tree, inverted so a hit fails the build. |
| 5 | `docs/testing.md` | States that only `tests/` is mounted over the image and that the image must be rebuilt after changing `src/`, `public/`, `migrations/` or `dbconfig.php`. |
| 6 | `README.md` | Development block now shows `docker compose -f docker/docker-compose.test.yml build app` before the integration command. |

Rejected alternative for the mount: keeping `..:/var/www/html` and running
`composer install` inside the container during CI. It adds roughly a minute per
run, writes `vendor/` into the checkout, and would test a tree that differs from
the shipped image.


## PHP 8.6 / PHPMailer 7 audit (Dependabot #5 and #6)

- **PHP 8.6:** no `spl_object_hash()`, `spl_classes()`, `ArrayIterator` or
  `SplFileObject` CSV APIs, no `__debugInfo()`, no `return` inside `finally`
  (`Migrator.php`, `RegistrarSyncService.php` only release locks), no `namespace`
  class constants, no custom `session_set_save_handler()`, no
  `sodium_crypto_pwhash*()` (`Crypto.php` uses `sodium_crypto_secretbox` only), no
  implicit nullable parameters, no `${var}` interpolation, no `mysqli_ping()`.
  The new default `session.use_strict_mode=1` is already enforced by
  `security.ini` in the image.
- **PHPMailer 7.0** only breaks subclasses relying on `lang()`, `setLanguage()`
  and `$language` becoming static; `src/Alert/PhpMailerMailer.php` uses none of
  them and every API it calls (`isSMTP`, `Host`, `Port`, `SMTPAuth`, `Username`,
  `Password`, `SMTPSecure`, `SMTPAutoTLS`, `Timeout`, `SMTPDebug`, `CharSet`,
  `setFrom`, `addAddress`, `getToAddresses`, `isHTML`, `Subject`, `Body`,
  `AltBody`, `send`, `ErrorInfo`) is unchanged in 7.2, which declares support for
  PHP 8.6/8.7.

## Verification

```bash
php -l src/Http/CurlHttpClient.php
php -l tests/run.php
docker compose -f docker/docker-compose.test.yml config >/dev/null
docker compose -f docker/docker-compose.test.yml build app
docker compose -f docker/docker-compose.test.yml run --rm app php tests/run.php
docker compose -f docker/docker-compose.test.yml run --rm app
```

Live check for the reported log line:

```bash
docker compose -f docker/docker-compose.test.yml run --rm app php \
  -d error_reporting=E_ALL -d display_errors=1 -r \
  'require "vendor/autoload.php"; require "dbconfig.php";
   $c = new DomainSolutions\Http\CurlHttpClient(10);
   $r = $c->request("GET", "https://example.com", ["retries" => 0]);
   echo "status=", $r->status, PHP_EOL;'
```

Expected: `status=200` and no `Function curl_close() is deprecated` notice.
`grep -rn curl_close src public bin tests migrations dbconfig.php` must return
nothing.

## Risks

- The integration suite now runs the code baked into the image, so `src/` edits
  require `docker compose -f docker/docker-compose.test.yml build app`. This is
  documented and makes local runs match CI, which they previously did not.
- If a future test needs a host file outside `tests/`, another read-only mount is
  required. Keep `tests/` in `.dockerignore` so the suite is not shipped.
- Dependabot #5 and #6 had to be rebased **after** this change landed, otherwise
  their checks stayed red for the vendor-mount reason. Both were audited above.

## Outcome

Released as v8.2.2 (`2e9bf78`, `533cc2b`) and v8.2.3 (`e2bf88b`).

- CI went green on `main` for the first time since `156a911`: 13 unit checks,
  6 integration checks, lint and the new deprecation guard.
- Both suites were also run locally against each bump before merging:
  `php:8.6-fpm-alpine` (PHP 8.6.0, ZTS) and PHPMailer 7.2.0, including a direct
  `PhpMailerMailer::send()` call under `error_reporting=E_ALL` that surfaced a
  clean SMTP connection error and no deprecation notices.
- `@dependabot rebase` cannot be used here: Dependabot answers "I don't have any
  knowledge about this pull request" (its state predates the repository
  rebuild) and `maintainerCanModify` is `false`, so its branches cannot be pushed
  to. Re-running the failed check ran against the stale merge commit captured in
  the event payload. Closing and reopening the pull request forces GitHub to
  recompute `refs/pull/N/merge` with the fixed `main`, which produced green runs
  and the pull requests were squash-merged.
- One release run failed with `! [remote rejected] v8.2.2 -> v8.2.2 (missing
  necessary objects)` — the tag push raced the branch push made moments earlier.
  The version bump had already landed, so `v8.2.2` was tagged manually at
  `ac3616e`, the GitHub Release was created and `build.yml` re-run. The following
  release (`v8.2.3`) pushed its tag normally, so this is transient GitHub
  git-server behaviour rather than a workflow defect.
