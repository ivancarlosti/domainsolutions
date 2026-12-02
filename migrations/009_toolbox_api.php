<?php

declare(strict_types=1);

namespace DomainSolutions\Migrations;

use DomainSolutions\Db\Database;
use DomainSolutions\Settings\SettingsRepository;

final class V009ToolboxApi
{
    public static function up(Database $db): void
    {
        $db->link()->query(
            "CREATE TABLE IF NOT EXISTS api_keys (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                label VARCHAR(120) NOT NULL,
                key_prefix VARCHAR(20) NOT NULL,
                key_hash CHAR(64) NOT NULL,
                allowed_ips TEXT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                request_count BIGINT NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                rotated_at DATETIME NULL,
                last_used_at DATETIME NULL,
                last_used_ip VARCHAR(45) NULL,
                UNIQUE KEY uq_api_keys_label (label),
                UNIQUE KEY uq_api_keys_hash (key_hash)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->link()->query(
            "CREATE TABLE IF NOT EXISTS api_request_log (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                api_key_id BIGINT NULL,
                method VARCHAR(8) NOT NULL,
                path VARCHAR(255) NOT NULL,
                status_code INT NOT NULL,
                ip_address VARCHAR(45) NULL,
                duration_ms INT NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_api_log_key_time (api_key_id, created_at),
                INDEX idx_api_log_time (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // ensureDefaults() inserts anything missing on every boot; doing it here
        // as well keeps a freshly migrated database consistent before the first
        // application request.
        $settings = new SettingsRepository($db);
        $settings->ensureDefaults();
        $settings->forget();
    }
}
