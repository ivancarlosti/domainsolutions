<?php

declare(strict_types=1);

namespace DomainSolutions\Db;

use mysqli_result;

final class Schema
{
    private static function identifier(string $value): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $value)) {
            throw new \InvalidArgumentException('Invalid SQL identifier: ' . $value);
        }

        return $value;
    }

    public static function hasColumn(Database $db, string $table, string $column): bool
    {
        $table = self::identifier($table);
        $column = $db->link()->real_escape_string(self::identifier($column));
        $result = $db->link()->query("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");

        return $result instanceof mysqli_result && $result->num_rows > 0;
    }

    public static function addColumn(Database $db, string $table, string $column, string $definition): void
    {
        if (self::hasColumn($db, $table, $column)) {
            return;
        }

        $db->link()->query('ALTER TABLE `' . self::identifier($table) . '` ADD COLUMN `' . self::identifier($column) . '` ' . $definition);
    }

    public static function hasIndex(Database $db, string $table, string $index): bool
    {
        $table = self::identifier($table);
        $index = $db->link()->real_escape_string(self::identifier($index));
        $result = $db->link()->query("SHOW INDEX FROM `{$table}` WHERE Key_name = '{$index}'");

        return $result instanceof mysqli_result && $result->num_rows > 0;
    }

    public static function addIndex(Database $db, string $table, string $index, string $definition): void
    {
        if (self::hasIndex($db, $table, $index)) {
            return;
        }

        $db->link()->query('ALTER TABLE `' . self::identifier($table) . '` ADD INDEX `' . self::identifier($index) . '` (' . $definition . ')');
    }
}
