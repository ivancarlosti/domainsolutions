<?php

declare(strict_types=1);

namespace DomainSolutions\Security;

use DateTimeImmutable;
use DateTimeZone;
use DomainSolutions\Db\Database;
use DomainSolutions\Support\Clock;

final class RateLimiter
{
    public function __construct(private Database $db, private Clock $clock)
    {
    }

    public function tooMany(string $key, int $limit = 10, int $windowMinutes = 15): bool
    {
        $cutoff = $this->clock->now()->modify('-' . $windowMinutes . ' minutes')->format('Y-m-d H:i:s');
        $count = $this->db->scalar(
            'SELECT COUNT(*) FROM ddns_auth_failures WHERE ip_address = ? AND created_at >= ?',
            [$key, $cutoff]
        );

        return (int) $count >= $limit;
    }

    public function record(string $key): void
    {
        $this->db->execute('INSERT INTO ddns_auth_failures (ip_address, created_at) VALUES (?, ?)', [
            $key,
            $this->clock->now()->format('Y-m-d H:i:s'),
        ]);
    }

    public function clear(string $key): void
    {
        $this->db->execute('DELETE FROM ddns_auth_failures WHERE ip_address = ?', [$key]);
    }

    public function prune(int $days = 7): void
    {
        $cutoff = new DateTimeImmutable('-' . $days . ' days', new DateTimeZone('UTC'));
        $this->db->execute('DELETE FROM ddns_auth_failures WHERE created_at < ?', [$cutoff->format('Y-m-d H:i:s')]);
    }
}
