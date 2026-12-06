<?php

declare(strict_types=1);

namespace DomainSolutions\Migrations;

use DomainSolutions\Db\Database;
use DomainSolutions\Db\Schema;

final class V010RegistrarManualOwnership
{
    public static function up(Database $db): void
    {
        // Expected RDAP entity handle for manually maintained registries such as
        // NIC.BR (Registro.br), which does not expose a domain-list API.
        Schema::addColumn(
            $db,
            'registrar_domains',
            'expected_handle',
            'VARCHAR(191) NULL AFTER domain'
        );
    }
}
