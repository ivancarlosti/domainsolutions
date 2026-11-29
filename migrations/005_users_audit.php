<?php

declare(strict_types=1);

namespace DomainSolutions\Migrations;

use DomainSolutions\Db\Database;
use DomainSolutions\Db\Schema;

final class V005UsersAudit
{
    public static function up(Database $db): void
    {
        Schema::addColumn($db, 'users', 'created_at', 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
        Schema::addColumn($db, 'users', 'last_login_at', 'DATETIME NULL');
        Schema::addColumn($db, 'users', 'last_login_ip', 'VARCHAR(45) NULL');
    }
}
