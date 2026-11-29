<?php

declare(strict_types=1);

namespace DomainSolutions\Db;

use RuntimeException;

final class Migrator
{
    public function __construct(private Database $db, private string $path)
    {
    }

    /**
     * @return list<string> applied migration names
     */
    public function run(): array
    {
        $this->db->link()->query(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(120) NOT NULL PRIMARY KEY,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $lockName = 'domain_solutions_migrations';
        $lock = $this->db->scalar('SELECT GET_LOCK(?, 30)', [$lockName]);
        if ((int) $lock !== 1) {
            throw new RuntimeException('Could not acquire the migration lock.');
        }

        try {
            $applied = array_column($this->db->fetchAll('SELECT version FROM schema_migrations'), 'version');
            $files = glob(rtrim($this->path, '/') . '/*.php') ?: [];
            sort($files);
            $ran = [];

            foreach ($files as $file) {
                $version = basename($file, '.php');
                if (in_array($version, $applied, true)) {
                    continue;
                }

                $class = 'DomainSolutions\\Migrations\\' . $this->className($version);
                if (!class_exists($class)) {
                    $before = get_declared_classes();
                    require_once $file;
                    $after = get_declared_classes();
                    $new = array_diff($after, $before);
                    $class = $new[0] ?? $class;
                }

                if (!class_exists($class) || !method_exists($class, 'up')) {
                    throw new RuntimeException('Migration has no up() method: ' . $file);
                }

                $this->db->transaction(function () use ($class, $version): void {
                    $class::up($this->db);
                    $this->db->execute('INSERT INTO schema_migrations (version) VALUES (?)', [$version]);
                });
                $ran[] = $version;
            }

            return $ran;
        } finally {
            $this->db->scalar('SELECT RELEASE_LOCK(?)', [$lockName]);
        }
    }

    private function className(string $version): string
    {
        $name = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $version)));
        if (preg_match('/^[0-9]/', $name)) {
            $name = 'V' . $name;
        }

        return $name;
    }
}
