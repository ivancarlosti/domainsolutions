<?php

declare(strict_types=1);

namespace DomainSolutions\Api;

use DomainSolutions\Db\Database;
use DomainSolutions\Support\Clock;

/**
 * Named API credentials.
 *
 * The secret is generated once and only its SHA-256 hash is stored, so a
 * database dump cannot be replayed against the API. The first characters are
 * kept as a display prefix to tell keys apart in the list.
 */
final class ApiKeyRepository
{
    public const PREFIX = 'ds_';
    private const SECRET_PATTERN = '/^ds_[a-f0-9]{48}$/';
    private const COLUMNS = 'id, label, key_prefix, allowed_ips, is_active, request_count, created_at, rotated_at, last_used_at, last_used_ip';

    public function __construct(private Database $db, private Clock $clock)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM api_keys ORDER BY is_active DESC, created_at DESC, id DESC');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM api_keys WHERE id = ?', [$id]);
    }

    public function count(): int
    {
        return (int) ($this->db->scalar('SELECT COUNT(*) FROM api_keys') ?? 0);
    }

    public function labelExists(string $label, ?int $exceptId = null): bool
    {
        $row = $exceptId === null
            ? $this->db->fetchOne('SELECT id FROM api_keys WHERE label = ?', [$label])
            : $this->db->fetchOne('SELECT id FROM api_keys WHERE label = ? AND id <> ?', [$label, $exceptId]);

        return $row !== null;
    }

    /**
     * @return array{id: int, key: string, prefix: string}
     */
    public function create(string $label, string $allowedIps): array
    {
        $secret = self::generate();
        $prefix = self::prefixOf($secret);
        $id = $this->db->insert(
            'INSERT INTO api_keys (label, key_prefix, key_hash, allowed_ips, is_active, created_at)
             VALUES (?, ?, ?, ?, 1, ?)',
            [$label, $prefix, self::hash($secret), $allowedIps, $this->clock->now()->format('Y-m-d H:i:s')]
        );

        return ['id' => $id, 'key' => $secret, 'prefix' => $prefix];
    }

    /**
     * Replace the secret of an existing key and invalidate the old value.
     */
    public function rotate(int $id): ?string
    {
        if ($this->find($id) === null) {
            return null;
        }

        $secret = self::generate();
        $this->db->execute(
            'UPDATE api_keys SET key_hash = ?, key_prefix = ?, rotated_at = ? WHERE id = ?',
            [self::hash($secret), self::prefixOf($secret), $this->clock->now()->format('Y-m-d H:i:s'), $id]
        );

        return $secret;
    }

    public function setActive(int $id, bool $active): void
    {
        $this->db->execute('UPDATE api_keys SET is_active = ? WHERE id = ?', [$active ? 1 : 0, $id]);
    }

    /**
     * Rename a key or change its address allow-list without touching the
     * secret, so rotating and re-scoping are independent operations.
     */
    public function update(int $id, string $label, string $allowedIps): void
    {
        $this->db->execute('UPDATE api_keys SET label = ?, allowed_ips = ? WHERE id = ?', [$label, $allowedIps, $id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM api_keys WHERE id = ?', [$id]);
        $this->db->execute('UPDATE api_request_log SET api_key_id = NULL WHERE api_key_id = ?', [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function authenticate(string $secret): ?array
    {
        $secret = trim($secret);
        if (preg_match(self::SECRET_PATTERN, $secret) !== 1) {
            return null;
        }

        $row = $this->db->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM api_keys WHERE key_hash = ?',
            [self::hash($secret)]
        );
        if ($row === null || (int) $row['is_active'] !== 1) {
            return null;
        }

        return $row;
    }

    public function touch(int $id, string $ip): void
    {
        $this->db->execute(
            'UPDATE api_keys SET request_count = request_count + 1, last_used_at = ?, last_used_ip = ? WHERE id = ?',
            [$this->clock->now()->format('Y-m-d H:i:s'), $ip !== '' ? $ip : null, $id]
        );
    }

    public static function generate(): string
    {
        return self::PREFIX . bin2hex(random_bytes(24));
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    public static function prefixOf(string $secret): string
    {
        return substr($secret, 0, 11);
    }
}
