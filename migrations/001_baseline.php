<?php

declare(strict_types=1);

namespace DomainSolutions\Migrations;

use DomainSolutions\Db\Database;

final class V001Baseline
{
    public static function up(Database $db): void
    {
        $db->link()->query(
            'CREATE TABLE IF NOT EXISTS users (
                id INT AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(255) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $db->link()->query(
            'CREATE TABLE IF NOT EXISTS aws_credentials (
                id INT AUTO_INCREMENT PRIMARY KEY,
                region VARCHAR(50) NOT NULL,
                access_key_id VARCHAR(255) NOT NULL,
                secret_access_key VARCHAR(255) NOT NULL,
                hosted_zone_id VARCHAR(255) NOT NULL,
                approved_fqdn VARCHAR(255) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $db->link()->query(
            "CREATE TABLE IF NOT EXISTS ddns_entries (
                id INT AUTO_INCREMENT PRIMARY KEY,
                ddns_fqdn VARCHAR(255) NOT NULL UNIQUE,
                ddns_password VARCHAR(255) NOT NULL,
                last_ipv4 VARCHAR(15) NULL,
                ttl INT NOT NULL DEFAULT 300,
                last_update TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->link()->query(
            'CREATE TABLE IF NOT EXISTS ddns_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                ddns_entry_id INT NOT NULL,
                action VARCHAR(50) NOT NULL,
                ip_address VARCHAR(15) NULL,
                details TEXT NULL,
                timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_ddns_logs_entry_time (ddns_entry_id, timestamp),
                CONSTRAINT fk_ddns_logs_entry FOREIGN KEY (ddns_entry_id) REFERENCES ddns_entries(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $db->link()->query(
            'CREATE TABLE IF NOT EXISTS recaptcha_keys (
                id INT AUTO_INCREMENT PRIMARY KEY,
                site_key VARCHAR(255) NOT NULL,
                secret_key VARCHAR(255) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }
}
