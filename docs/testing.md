# Testing

## Lint

```bash
composer lint
```

Runs `php -l` over `public/`, `src/`, `bin/`, `migrations/`, `tests/` and
`dbconfig.php`.

## Unit tests

```bash
composer test
```

`tests/run.php` covers:

* approved FQDN exact/wildcard matching, hostname normalization and form
  hostname examples
* domain status normalization, including prohibited-status locks and expiry
* secret encryption round-trip and masking
* locale completeness, placeholder parity, negotiation and RTL direction
* ENOM, OpenSRS, OpenProvider, 101Domain and AWS Route 53 Domains adapters
  (the AWS test uses the SDK `MockHandler`, the others use fixtures)
* the authentication configuration matrix and the reCAPTCHA verifier
* toolbox targets (domain/IP/AS normalization and the forbidden-address rules),
  unknown/invalid tool requests, the RDAP summary flattener, the HTTPS-only
  redirect policy, RDAP concurrency/cache options and busy-to-429 mapping
* the cross-process request gate, response cache expiry/corruption handling and
  RDAP backpressure path
* API key secret shape (`ds_` + 48 hex, hashed) and `IpMatcher` list validation
  (addresses, CIDR ranges and comments)
* the existing SSO helper suite

Fixtures live in `tests/fixtures/`. The tests use a fake HTTP client, so they do
not contact registrars and do not need credentials.

The test process sets `APP_SECRET` and fake provider credentials before loading
`dbconfig.php`.

`tests/auth_test.php` runs one PHP subprocess per scenario because `AUTH_METHOD`
and the related variables are read once as constants. It covers a valid account,
a missing or too short password, a password equal to the login, a non-e-mail
login, half-configured reCAPTCHA keys, missing Keycloak values, the derived
redirect URI, `none` and an unknown method. Run it on its own with:

```bash
php tests/auth_test.php
```

## Integration tests

```bash
docker compose -f docker/docker-compose.test.yml run --rm app
```

The compose file builds the production image, starts MariaDB 12.3.4, mounts the
`tests/` directory over the image (the image itself excludes `tests/` through
`.dockerignore`) and runs `tests/integration.php` with `AUTH_METHOD=none`, so the
suite never depends on real sign-in credentials. Because the code under test is
the code baked into the image, rebuild it after changing `src/`, `public/`,
`migrations/` or `dbconfig.php`:

```bash
docker compose -f docker/docker-compose.test.yml build app
```

It covers:

* migration/schema creation
* encrypted AWS secret at rest and round-trip through the repository
* DDNS password hashing, logs and counts
* registrar upsert/soft-delete
* alert engine deduplication, delivery, no-repeat and resolve
* settings secret round-trip
* API key storage (SHA-256 hash + prefix, never the secret), rotation, rename,
  enable/disable, last-used tracking and the IP allow-list matcher
* the API request log feeding the rate limiter, the summary counters and the
  retention pruning

The integration database is disposable; destroy it with:

```bash
docker compose -f docker/docker-compose.test.yml down -v
```

## Page smoke checks

```bash
for page in tools.php manage_api.php dashboard.php; do
  docker compose -f docker/docker-compose.test.yml run --rm --entrypoint php \
    app tests/pages_smoke.php "$page"
done
docker compose -f docker/docker-compose.test.yml run --rm --entrypoint php \
  app tests/pages_smoke.php tools.php post
docker compose -f docker/docker-compose.test.yml run --rm --entrypoint php \
  app tests/pages_smoke.php manage_api.php post
```

`tests/pages_smoke.php` renders a page with `AUTH_METHOD=none`, fails when the
markup is incomplete or a PHP warning leaks into the output, rejects a tool run
with an invalid target (no network call) and creates a key through the API page
form, then removes it. It needs the integration database, so run it in the same
container as the integration suite.

## CI expectations

Every pull request should pass lint, unit tests, integration tests and the
existing CodeQL/Dependabot checks. Keep fixtures and locale catalogs updated when
adding a provider or a UI string.

## Manual smoke test

1. `docker compose up -d`.
2. Open `/setup.php?token=...` and create an administrator.
3. Configure AWS credentials and test the connection.
4. Create an `A` DDNS entry and call `update.php` with the entry password.
5. Create an `AAAA` entry and verify an IPv6 update.
6. Configure a registrar and run a sync.
7. Configure SMTP and send a test e-mail.
8. Run alerts in preview, then for real.
9. Switch language to Arabic and verify the RTL layout.
10. Switch theme between system/light/dark.
