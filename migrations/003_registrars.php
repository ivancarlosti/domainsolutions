<?php

declare(strict_types=1);

namespace DomainSolutions\Migrations;

use DomainSolutions\Db\Database;

final class V003Registrars
{
    public static function up(Database $db): void
    {
        $db->link()->query(
            'CREATE TABLE IF NOT EXISTS registrar_domains (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                provider VARCHAR(32) NOT NULL,
                account VARCHAR(128) NOT NULL DEFAULT "default",
                provider_domain_id VARCHAR(191) NULL,
                domain VARCHAR(191) NOT NULL,
                status VARCHAR(32) NOT NULL DEFAULT "unknown",
                provider_status VARCHAR(191) NULL,
                registry_statuses VARCHAR(500) NULL,
                renewal_mode VARCHAR(32) NULL,
                expires_at DATETIME NULL,
                renewal_at DATETIME NULL,
                auto_renew TINYINT(1) NULL,
                locked TINYINT(1) NULL,
                nameservers TEXT NULL,
                is_present TINYINT(1) NOT NULL DEFAULT 1,
                first_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_synced_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_registrar_domain (provider, account, domain),
                INDEX idx_registrar_status (status),
                INDEX idx_registrar_expiry (expires_at),
                INDEX idx_registrar_present (is_present, provider),
                INDEX idx_registrar_last_seen (last_seen_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $db->link()->query(
            'CREATE TABLE IF NOT EXISTS registrar_sync_state (
                provider VARCHAR(32) NOT NULL,
                account VARCHAR(128) NOT NULL DEFAULT "default",
                is_running TINYINT(1) NOT NULL DEFAULT 0,
                locked_until DATETIME NULL,
                last_started_at DATETIME NULL,
                last_finished_at DATETIME NULL,
                last_success_at DATETIME NULL,
                last_error TEXT NULL,
                last_domain_count INT NOT NULL DEFAULT 0,
                last_missing_expiry_count INT NOT NULL DEFAULT 0,
                last_duration_ms INT NOT NULL DEFAULT 0,
                PRIMARY KEY (provider, account)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }
}
