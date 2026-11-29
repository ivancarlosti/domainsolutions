<?php

declare(strict_types=1);

namespace DomainSolutions\Ddns;

use DomainSolutions\Db\Database;
use DomainSolutions\Support\Clock;

final class DdnsRepository
{
    public function __construct(private Database $db, private Clock $clock)
    {
    }

    public function findByFqdn(string $fqdn): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, ddns_fqdn, ddns_password, password_hash, record_type, last_ip, last_ipv4,
                    last_update, last_seen_at, enabled, ttl, description, created_at
             FROM ddns_entries WHERE ddns_fqdn = ? LIMIT 1',
            [rtrim(strtolower($fqdn), '.')]
        );
    }

    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM ddns_entries WHERE id = ?', [$id]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(string $search = ''): array
    {
        $sql = 'SELECT * FROM ddns_entries';
        $params = [];
        if ($search !== '') {
            $sql .= ' WHERE ddns_fqdn LIKE ? OR description LIKE ?';
            $params = ['%' . $search . '%', '%' . $search . '%'];
        }
        $sql .= ' ORDER BY ddns_fqdn ASC';

        return $this->db->fetchAll($sql, $params);
    }

    public function create(
        string $fqdn,
        string $password,
        string $ip,
        string $type,
        int $ttl,
        string $description = ''
    ): int {
        $now = $this->clock->now()->format('Y-m-d H:i:s');

        return $this->db->insert(
            'INSERT INTO ddns_entries
                (ddns_fqdn, password_hash, record_type, last_ip, last_ipv4, last_seen_at, last_update, ttl, description, enabled, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)',
            [
                $fqdn,
                password_hash($password, PASSWORD_DEFAULT),
                $type,
                $ip,
                $type === 'A' ? $ip : null,
                $now,
                $now,
                $ttl,
                $description,
                $now,
            ]
        );
    }

    public function setPassword(int $id, string $password): void
    {
        $this->db->execute(
            'UPDATE ddns_entries SET password_hash = ?, ddns_password = NULL WHERE id = ?',
            [password_hash($password, PASSWORD_DEFAULT), $id]
        );
    }

    public function setEnabled(int $id, bool $enabled): void
    {
        $this->db->execute('UPDATE ddns_entries SET enabled = ? WHERE id = ?', [$enabled ? 1 : 0, $id]);
    }

    public function updateRecord(int $id, string $ip, string $type): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $this->db->execute(
            'UPDATE ddns_entries SET last_ip = ?, last_ipv4 = ?, last_update = ?, last_seen_at = ? WHERE id = ?',
            [$ip, $type === 'A' ? $ip : null, $now, $now, $id]
        );
    }

    public function updateDnsRecord(int $id, string $ip, string $type): void
    {
        $this->db->execute(
            'UPDATE ddns_entries SET last_ip = ?, last_ipv4 = ?, last_update = ? WHERE id = ?',
            [$ip, $type === 'A' ? $ip : null, $this->clock->now()->format('Y-m-d H:i:s'), $id]
        );
    }

    public function updateDetails(int $id, int $ttl, string $description, string $type): void
    {
        $this->db->execute(
            'UPDATE ddns_entries SET ttl = ?, description = ?, record_type = ? WHERE id = ?',
            [$ttl, $description, $type, $id]
        );
    }

    public function touchSeen(int $id, string $ip): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $this->db->execute(
            'UPDATE ddns_entries SET last_seen_at = ?, last_ip = COALESCE(last_ip, ?) WHERE id = ?',
            [$now, $ip, $id]
        );
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM ddns_entries WHERE id = ?', [$id]);
    }

    public function log(int $id, string $action, string $ip, string $details = ''): void
    {
        $this->db->execute(
            'INSERT INTO ddns_logs (ddns_entry_id, action, ip_address, details, timestamp) VALUES (?, ?, ?, ?, ?)',
            [$id, $action, $ip, $details, $this->clock->now()->format('Y-m-d H:i:s')]
        );
    }

    /**
     * @return array{total: int, active: int, silent: int}
     */
    public function counts(int $silentHours): array
    {
        $cutoff = $this->clock->now()->modify('-' . $silentHours . ' hours')->format('Y-m-d H:i:s');

        return [
            'total' => (int) ($this->db->scalar('SELECT COUNT(*) FROM ddns_entries') ?? 0),
            'active' => (int) ($this->db->scalar('SELECT COUNT(*) FROM ddns_entries WHERE enabled = 1') ?? 0),
            'silent' => (int) ($this->db->scalar(
                'SELECT COUNT(*) FROM ddns_entries
                 WHERE enabled = 1 AND COALESCE(last_seen_at, created_at, last_update) < ?',
                [$cutoff]
            ) ?? 0),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function silent(int $hours): array
    {
        $cutoff = $this->clock->now()->modify('-' . $hours . ' hours')->format('Y-m-d H:i:s');

        return $this->db->fetchAll(
            'SELECT * FROM ddns_entries
             WHERE enabled = 1 AND COALESCE(last_seen_at, created_at, last_update) < ?
             ORDER BY COALESCE(last_seen_at, created_at, last_update) ASC',
            [$cutoff]
        );
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function logs(?int $entryId, int $page, int $perPage): array
    {
        $where = '';
        $params = [];
        if ($entryId !== null) {
            $where = ' WHERE l.ddns_entry_id = ?';
            $params[] = $entryId;
        }
        $total = (int) ($this->db->scalar('SELECT COUNT(*) FROM ddns_logs l' . $where, $params) ?? 0);
        $offset = max(0, ($page - 1) * $perPage);
        $rows = $this->db->fetchAll(
            'SELECT l.*, d.ddns_fqdn FROM ddns_logs l
             LEFT JOIN ddns_entries d ON d.id = l.ddns_entry_id' . $where . '
             ORDER BY l.timestamp DESC, l.id DESC LIMIT ? OFFSET ?',
            [...$params, $perPage, $offset]
        );

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentLogs(int $limit = 6): array
    {
        return $this->db->fetchAll(
            'SELECT l.*, d.ddns_fqdn FROM ddns_logs l
             LEFT JOIN ddns_entries d ON d.id = l.ddns_entry_id
             ORDER BY l.timestamp DESC, l.id DESC LIMIT ?',
            [$limit]
        );
    }

    public function migrateLegacyPassword(array $entry, string $plain): bool
    {
        $legacy = $entry['ddns_password'] ?? null;
        if (($entry['password_hash'] ?? null) !== null || !is_string($legacy) || $legacy === '') {
            return false;
        }
        if (!hash_equals($legacy, $plain)) {
            return false;
        }

        $this->setPassword((int) $entry['id'], $plain);

        return true;
    }
}

