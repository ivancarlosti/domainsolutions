# Migrations

Migrations live in `migrations/` and are applied by
`DomainSolutions\Db\Migrator`. Applied versions are recorded in
`schema_migrations`.

## Running

Automatically on application boot when `DS_AUTO_MIGRATE=true`, or explicitly:

```bash
php bin/migrate.php
```

The runner takes a MySQL named lock (`domain_solutions_migrations`) so web and
CLI boots cannot apply migrations concurrently. Each migration runs inside a
transaction; DDL that MySQL auto-commits is written idempotently with
`Schema::hasColumn` / `Schema::hasIndex` checks.

A migration is a class with a static `up(Database $db)` method. File names are
versioned and mapped into the Composer classmap:

```php
final class V007Example
{
    public static function up(Database $db): void
    {
        Schema::addColumn($db, 'ddns_entries', 'example', 'VARCHAR(64) NULL');
    }
}
```

## Baseline and upgrade path

| Version | Purpose |
| --- | --- |
| `001_baseline` | Original users, AWS, DDNS, logs and reCAPTCHA tables |
| `002_ddns_security` | Hashes DDNS passwords, adds `last_seen_at`, `record_type`, IPv6, enabled flag, failure log; removes `ON UPDATE` from `last_update` |
| `003_registrars` | Registrar domain pool and sync state |
| `004_settings_alerts` | Settings, alert state and alert history |
| `005_users_audit` | User creation and last sign-in fields |
| `006_indexes` | Silent-client and log indexes |
| `007_encrypt_aws_secret` | Encrypts legacy plaintext AWS secrets when `APP_SECRET` is configured |
| `008_widen_strings` | Allows full-length domain names, provider statuses and alert subjects |

Existing installs keep their data. `001` uses `CREATE TABLE IF NOT EXISTS`, then
later migrations add or modify columns. Fresh installs follow the same path.

## Notes

* DDNS passwords are hashed before the plaintext column is cleared.
* Existing timestamps are copied into `last_seen_at`/`last_ip` where possible.
* `last_update` keeps its historical values but no longer changes automatically.
* No automatic rollback is provided. Restore a database backup to go back.
* Back up the database and `APP_SECRET` together; encrypted secrets need the same
  key after a restore.
