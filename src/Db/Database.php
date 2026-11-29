<?php

declare(strict_types=1);

namespace DomainSolutions\Db;

use mysqli;
use mysqli_result;
use mysqli_stmt;
use RuntimeException;
use Throwable;

final class Database
{
    private mysqli $link;

    public function __construct(string $host, string $username, string $password, string $name)
    {
        if ($name === '') {
            throw new RuntimeException('Database name is not configured.');
        }

        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $this->link = new mysqli($host, $username, $password, $name);
        $this->link->set_charset('utf8mb4');
    }

    public function link(): mysqli
    {
        return $this->link;
    }

    /**
     * @param list<int|float|string|null|bool> $params
     */
    public function execute(string $sql, array $params = []): mysqli_stmt
    {
        $stmt = $this->link->prepare($sql);
        if ($params !== []) {
            $types = '';
            foreach ($params as $value) {
                $types .= match (true) {
                    is_int($value), is_bool($value) => 'i',
                    is_float($value) => 'd',
                    default => 's',
                };
            }
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();

        return $stmt;
    }

    /**
     * @param list<int|float|string|null|bool> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->execute($sql, $params);
        $result = $stmt->get_result();
        $rows = $result instanceof mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();

        return $rows;
    }

    /**
     * @param list<int|float|string|null|bool> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $rows = $this->fetchAll($sql, $params);

        return $rows[0] ?? null;
    }

    /**
     * @param list<int|float|string|null|bool> $params
     */
    public function scalar(string $sql, array $params = []): mixed
    {
        $row = $this->fetchOne($sql, $params);
        if ($row === null) {
            return null;
        }

        return reset($row);
    }

    /**
     * @param list<int|float|string|null|bool> $params
     */
    public function insert(string $sql, array $params = []): int
    {
        $stmt = $this->execute($sql, $params);
        $id = (int) $this->link->insert_id;
        $stmt->close();

        return $id;
    }

    /**
     * @param list<int|float|string|null|bool> $params
     */
    public function affected(string $sql, array $params = []): int
    {
        $stmt = $this->execute($sql, $params);
        $count = $stmt->affected_rows;
        $stmt->close();

        return $count;
    }

    public function transaction(callable $callback): mixed
    {
        $this->link->begin_transaction();
        try {
            $result = $callback($this);
            $this->link->commit();

            return $result;
        } catch (Throwable $e) {
            $this->link->rollback();
            throw $e;
        }
    }

    public function tableExists(string $table): bool
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return false;
        }

        $result = $this->link->query("SHOW TABLES LIKE '" . $this->link->real_escape_string($table) . "'");

        return $result instanceof mysqli_result && $result->num_rows > 0;
    }
}
