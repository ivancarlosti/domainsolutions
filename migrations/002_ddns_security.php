<?php

declare(strict_types=1);

namespace DomainSolutions\Migrations;

use DomainSolutions\Db\Database;
use DomainSolutions\Db\Schema;

final class V002DdnsSecurity
{
    public static function up(Database $db): void
    {
        $db->link()->query('ALTER TABLE ddns_entries MODIFY ddns_password VARCHAR(255) NULL');
        Schema::addColumn($db, 'ddns_entries', 'password_hash', 'VARCHAR(255) NULL AFTER ddns_password');
        Schema::addColumn($db, 'ddns_entries', 'record_type', "VARCHAR(8) NOT NULL DEFAULT 'A'");
        Schema::addColumn($db, 'ddns_entries', 'last_ip', 'VARCHAR(45) NULL');
        Schema::addColumn($db, 'ddns_entries', 'last_seen_at', 'DATETIME NULL');
        Schema::addColumn($db, 'ddns_entries', 'enabled', 'TINYINT(1) NOT NULL DEFAULT 1');
        Schema::addColumn($db, 'ddns_entries', 'description', 'VARCHAR(255) NULL');
        Schema::addColumn($db, 'ddns_entries', 'created_at', 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');

        $db->link()->query('UPDATE ddns_entries SET last_ip = last_ipv4 WHERE last_ip IS NULL');
        $db->link()->query('UPDATE ddns_entries SET last_seen_at = last_update WHERE last_seen_at IS NULL');
        $db->link()->query('UPDATE ddns_entries SET created_at = COALESCE(last_update, UTC_TIMESTAMP()) WHERE created_at IS NULL');

        $rows = $db->fetchAll(
            "SELECT id, ddns_password FROM ddns_entries
             WHERE password_hash IS NULL AND ddns_password IS NOT NULL AND ddns_password <> ''"
        );
        foreach ($rows as $row) {
            $db->execute('UPDATE ddns_entries SET password_hash = ?, ddns_password = NULL WHERE id = ?', [
                password_hash((string) $row['ddns_password'], PASSWORD_DEFAULT),
                (int) $row['id'],
            ]);
        }

        // Silent-client detection needs a timestamp that only changes on real DNS updates.
        $db->link()->query('ALTER TABLE ddns_entries MODIFY last_update TIMESTAMP NULL DEFAULT NULL');
        $db->link()->query('ALTER TABLE ddns_entries MODIFY last_ipv4 VARCHAR(45) NULL');
        $db->link()->query('ALTER TABLE ddns_logs MODIFY ip_address VARCHAR(45) NULL');

        $db->link()->query(
            'CREATE TABLE IF NOT EXISTS ddns_auth_failures (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                ip_address VARCHAR(45) NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_auth_failures_ip_time (ip_address, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }
}
