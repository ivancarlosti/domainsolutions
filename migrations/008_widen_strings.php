<?php

declare(strict_types=1);

namespace DomainSolutions\Migrations;

use DomainSolutions\Db\Database;

final class V008WidenStrings
{
    public static function up(Database $db): void
    {
        $db->link()->query(
            'ALTER TABLE registrar_domains
                MODIFY domain VARCHAR(255) NOT NULL,
                MODIFY provider_status VARCHAR(500) NULL'
        );
        $db->link()->query(
            'ALTER TABLE alert_state
                MODIFY alert_key VARCHAR(320) NOT NULL,
                MODIFY subject VARCHAR(500) NOT NULL'
        );
        $db->link()->query(
            'ALTER TABLE alert_log MODIFY subject VARCHAR(500) NOT NULL'
        );
    }
}
