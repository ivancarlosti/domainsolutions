<?php

declare(strict_types=1);

namespace DomainSolutions\Migrations;

use DomainSolutions\Db\Database;

final class V011RegistrarSyncJobs
{
    public static function up(Database $db): void
    {
        // Background sync queue. A web request only enqueues a row; the sync
        // itself runs after the response is flushed so slow providers never
        // keep the browser waiting on "Sync now".
        $db->link()->query(
            'CREATE TABLE IF NOT EXISTS registrar_sync_jobs (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                provider VARCHAR(32) NOT NULL,
                account VARCHAR(128) NOT NULL DEFAULT "default",
                status VARCHAR(16) NOT NULL DEFAULT "pending",
                requested_by VARCHAR(191) NULL,
                requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                started_at DATETIME NULL,
                finished_at DATETIME NULL,
                domain_count INT NOT NULL DEFAULT 0,
                missing_expiry_count INT NOT NULL DEFAULT 0,
                duration_ms INT NOT NULL DEFAULT 0,
                error TEXT NULL,
                INDEX idx_registrar_sync_jobs_status (status, requested_at),
                INDEX idx_registrar_sync_jobs_provider (provider, account, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }
}
