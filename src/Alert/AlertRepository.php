<?php

declare(strict_types=1);

namespace DomainSolutions\Alert;

use DomainSolutions\Db\Database;
use DomainSolutions\Support\Clock;

final class AlertRepository
{
    public function __construct(private Database $db, private Clock $clock)
    {
    }

    public function find(string $key): ?array
    {
        return $this->db->fetchOne('SELECT * FROM alert_state WHERE alert_key = ?', [$key]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function active(): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM alert_state WHERE resolved_at IS NULL ORDER BY
             CASE severity WHEN "critical" THEN 1 WHEN "warning" THEN 2 ELSE 3 END, last_seen_at DESC'
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(int $limit = 100): array
    {
        return $this->db->fetchAll('SELECT * FROM alert_state ORDER BY last_seen_at DESC LIMIT ?', [$limit]);
    }

    public function activeCount(): int
    {
        return (int) ($this->db->scalar('SELECT COUNT(*) FROM alert_state WHERE resolved_at IS NULL') ?? 0);
    }

    public function upsert(AlertIssue $issue): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO alert_state
                (alert_key, kind, severity, subject, context_json, first_seen_at, last_seen_at, resolved_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NULL)
             ON DUPLICATE KEY UPDATE
                severity = VALUES(severity),
                subject = VALUES(subject),
                context_json = VALUES(context_json),
                last_seen_at = VALUES(last_seen_at),
                resolved_at = NULL',
            [
                $issue->key,
                $issue->kind,
                $issue->severity,
                $issue->subject,
                json_encode($issue->context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $now,
                $now,
            ]
        );
    }

    /**
     * @param list<string> $activeKeys
     */
    public function resolveMissing(array $activeKeys): int
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        if ($activeKeys === []) {
            return $this->db->affected('UPDATE alert_state SET resolved_at = ? WHERE resolved_at IS NULL', [$now]);
        }

        $placeholders = implode(',', array_fill(0, count($activeKeys), '?'));
        return $this->db->affected(
            "UPDATE alert_state SET resolved_at = ? WHERE resolved_at IS NULL AND alert_key NOT IN ({$placeholders})",
            [$now, ...$activeKeys]
        );
    }

    /**
     * @param list<string> $keys
     */
    public function markSent(array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $this->db->execute("UPDATE alert_state SET last_sent_at = ? WHERE alert_key IN ({$placeholders})", [$now, ...$keys]);
    }

    public function log(string $kind, string $recipients, string $subject, int $itemCount, string $status, string $error = ''): void
    {
        $this->db->execute(
            'INSERT INTO alert_log (sent_at, kind, recipients, subject, item_count, status, error) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$this->clock->now()->format('Y-m-d H:i:s'), $kind, $recipients, $subject, $itemCount, $status, $error]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function history(int $limit = 50): array
    {
        return $this->db->fetchAll('SELECT * FROM alert_log ORDER BY sent_at DESC, id DESC LIMIT ?', [$limit]);
    }

    public function lastLog(): ?array
    {
        return $this->db->fetchOne('SELECT * FROM alert_log ORDER BY id DESC LIMIT 1');
    }
}
