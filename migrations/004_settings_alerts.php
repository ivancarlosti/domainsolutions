<?php

declare(strict_types=1);

namespace DomainSolutions\Migrations;

use DomainSolutions\Db\Database;

final class V004SettingsAlerts
{
    public static function up(Database $db): void
    {
        $db->link()->query(
            'CREATE TABLE IF NOT EXISTS settings (
                setting_key VARCHAR(80) NOT NULL PRIMARY KEY,
                setting_value TEXT NULL,
                is_secret TINYINT(1) NOT NULL DEFAULT 0,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $db->link()->query(
            'CREATE TABLE IF NOT EXISTS alert_state (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                alert_key VARCHAR(191) NOT NULL UNIQUE,
                kind VARCHAR(40) NOT NULL,
                severity VARCHAR(20) NOT NULL DEFAULT "info",
                subject VARCHAR(255) NOT NULL,
                context_json TEXT NULL,
                first_seen_at DATETIME NOT NULL,
                last_seen_at DATETIME NOT NULL,
                last_sent_at DATETIME NULL,
                resolved_at DATETIME NULL,
                INDEX idx_alert_active (resolved_at, kind),
                INDEX idx_alert_last_sent (last_sent_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $db->link()->query(
            'CREATE TABLE IF NOT EXISTS alert_log (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                kind VARCHAR(40) NOT NULL,
                recipients TEXT NOT NULL,
                subject VARCHAR(255) NOT NULL,
                item_count INT NOT NULL DEFAULT 0,
                status VARCHAR(20) NOT NULL,
                error TEXT NULL,
                INDEX idx_alert_log_sent (sent_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $defaults = [
            'default_locale' => 'en-US',
            'default_theme' => 'system',
            'alerts_enabled' => defined('ALERTS_ENABLED') && ALERTS_ENABLED ? '1' : '0',
            'alert_recipients' => defined('ALERT_TO') ? ALERT_TO : '',
            'alert_domain_days' => defined('ALERT_DOMAIN_DAYS') ? ALERT_DOMAIN_DAYS : '30,14,7,3,1',
            'alert_ddns_silent_hours' => defined('ALERT_DDNS_SILENT_HOURS') ? (string) ALERT_DDNS_SILENT_HOURS : '48',
            'alert_repeat_hours' => defined('ALERT_REPEAT_HOURS') ? (string) ALERT_REPEAT_HOURS : '24',
            'alert_expired_repeat_days' => defined('ALERT_EXPIRED_REPEAT_DAYS') ? (string) ALERT_EXPIRED_REPEAT_DAYS : '7',
            'smtp_host' => defined('SMTP_HOST') ? SMTP_HOST : '',
            'smtp_port' => defined('SMTP_PORT') ? (string) SMTP_PORT : '587',
            'smtp_encryption' => defined('SMTP_ENCRYPTION') ? SMTP_ENCRYPTION : 'tls',
            'smtp_username' => defined('SMTP_USERNAME') ? SMTP_USERNAME : '',
            'smtp_password' => '',
            'smtp_from_email' => defined('SMTP_FROM_EMAIL') ? SMTP_FROM_EMAIL : '',
            'smtp_from_name' => defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Domain Solutions',
        ];
        foreach ($defaults as $key => $value) {
            $db->execute('INSERT IGNORE INTO settings (setting_key, setting_value, is_secret) VALUES (?, ?, 0)', [$key, $value]);
        }
    }
}
