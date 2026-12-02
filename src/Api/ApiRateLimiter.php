<?php

declare(strict_types=1);

namespace DomainSolutions\Api;

use DomainSolutions\Db\Database;
use DomainSolutions\Support\Clock;

/**
 * Per-key sliding-window limiter backed by the request log.
 */
final class ApiRateLimiter
{
    public function __construct(private Database $db, private Clock $clock)
    {
    }

    public function tooMany(int $keyId, int $limit, int $windowSeconds = 60): bool
    {
        if ($limit <= 0) {
            return false;
        }

        $since = $this->clock->now()->modify('-' . max(1, $windowSeconds) . ' seconds')->format('Y-m-d H:i:s');
        $count = (int) ($this->db->scalar(
            'SELECT COUNT(*) FROM api_request_log WHERE api_key_id = ? AND created_at >= ?',
            [$keyId, $since]
        ) ?? 0);

        return $count >= $limit;
    }

    public function record(?int $keyId, string $method, string $path, int $status, ?string $ip, int $durationMs): void
    {
        $this->db->execute(
            'INSERT INTO api_request_log (api_key_id, method, path, status_code, ip_address, duration_ms, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $keyId,
                strtoupper(mb_substr($method, 0, 8)),
                mb_substr($path, 0, 255),
                $status,
                $ip !== null && $ip !== '' ? mb_substr($ip, 0, 45) : null,
                max(0, $durationMs),
                $this->clock->now()->format('Y-m-d H:i:s'),
            ]
        );
    }

    public function prune(int $days): int
    {
        $cutoff = $this->clock->now()->modify('-' . max(1, $days) . ' days')->format('Y-m-d H:i:s');

        return $this->db->affected('DELETE FROM api_request_log WHERE created_at < ?', [$cutoff]);
    }

    /**
     * @return array{total: int, last_24h: int, errors_24h: int, avg_ms_24h: int}
     */
    public function summary(): array
    {
        $since = $this->clock->now()->modify('-24 hours')->format('Y-m-d H:i:s');

        return [
            'total' => (int) ($this->db->scalar('SELECT COUNT(*) FROM api_request_log') ?? 0),
            'last_24h' => (int) ($this->db->scalar('SELECT COUNT(*) FROM api_request_log WHERE created_at >= ?', [$since]) ?? 0),
            'errors_24h' => (int) ($this->db->scalar('SELECT COUNT(*) FROM api_request_log WHERE created_at >= ? AND status_code >= 400', [$since]) ?? 0),
            'avg_ms_24h' => (int) round((float) ($this->db->scalar('SELECT AVG(duration_ms) FROM api_request_log WHERE created_at >= ?', [$since]) ?? 0)),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 25): array
    {
        return $this->db->fetchAll(
            'SELECT l.id, l.api_key_id, l.method, l.path, l.status_code, l.ip_address, l.duration_ms, l.created_at, k.label
             FROM api_request_log l LEFT JOIN api_keys k ON k.id = l.api_key_id
             ORDER BY l.id DESC LIMIT ?',
            [max(1, $limit)]
        );
    }
}
