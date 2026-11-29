<?php

declare(strict_types=1);

namespace DomainSolutions\Migrations;

use DomainSolutions\Db\Database;
use DomainSolutions\Security\Crypto;

final class V007EncryptAwsSecret
{
    public static function up(Database $db): void
    {
        if (!Crypto::isConfigured()) {
            return;
        }

        $rows = $db->fetchAll(
            "SELECT id, secret_access_key FROM aws_credentials
             WHERE secret_access_key <> '' AND secret_access_key NOT LIKE 'enc:v1:%'"
        );

        foreach ($rows as $row) {
            $encrypted = Crypto::encrypt((string) $row['secret_access_key']);
            $db->execute('UPDATE aws_credentials SET secret_access_key = ? WHERE id = ?', [
                $encrypted,
                (int) $row['id'],
            ]);
        }
    }
}
