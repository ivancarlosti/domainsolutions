<?php

declare(strict_types=1);

namespace DomainSolutions\Migrations;

use DomainSolutions\Db\Database;
use DomainSolutions\Db\Schema;

final class V006Indexes
{
    public static function up(Database $db): void
    {
        Schema::addIndex($db, 'ddns_entries', 'idx_ddns_last_seen', 'last_seen_at');
        Schema::addIndex($db, 'ddns_entries', 'idx_ddns_enabled', 'enabled');
        Schema::addIndex($db, 'ddns_logs', 'idx_ddns_logs_time', 'timestamp');
    }
}
