<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DomainSolutions\Db\Database;
use DomainSolutions\Support\Clock;

/**
 * Small SQL-backed queue for registrar synchronisations.
 *
 * The sync itself can take minutes (Registro.br RDAP lookups are throttled), so
 * the web request only enqueues a row and returns. A background worker claims
 * pending rows atomically, which also makes concurrent requests safe: only one
 * worker can run a given job.
 */
final class RegistrarSyncQueue
{
    public const PENDING = 'pending';
    public const RUNNING = 'running';
    public const SUCCESS = 'success';
    public const FAILED = 'failed';
    public const SKIPPED = 'skipped';

    /** A running job is only reaped after this grace period. */
    private const RUNNING_STALE_MINUTES = 2;

    /** Pending jobs are only reaped when no job is running. */
    private const PENDING_STALE_MINUTES = 30;

    public function __construct(private Database $db, private Clock $clock, private string $root = '')
    {
    }

    /**
     * Queue a provider sync. Returns the new job id, or null when a job for the
     * same provider is already pending or running.
     */
    public function enqueue(string $provider, string $account, ?string $requestedBy = null): ?int
    {
        $this->recoverStale();

        $existing = $this->db->fetchOne(
            'SELECT id, status FROM registrar_sync_jobs
             WHERE provider = ? AND account = ? AND status IN (?, ?)
             ORDER BY id DESC LIMIT 1',
            [$provider, $account, self::PENDING, self::RUNNING]
        );
        if ($existing !== null) {
            return null;
        }

        $now = $this->clock->now()->format('Y-m-d H:i:s');

        return $this->db->insert(
            'INSERT INTO registrar_sync_jobs
                (provider, account, status, requested_by, requested_at)
             VALUES (?, ?, ?, ?, ?)',
            [$provider, $account, self::PENDING, $requestedBy, $now]
        );
    }

    /**
     * @return list<int>
     */
    public function pendingIds(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id FROM registrar_sync_jobs WHERE status = ? ORDER BY id ASC',
            [self::PENDING]
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    public function claim(int $id): bool
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');

        return $this->db->affected(
            'UPDATE registrar_sync_jobs SET status = ?, started_at = ? WHERE id = ? AND status = ?',
            [self::RUNNING, $now, $id, self::PENDING]
        ) > 0;
    }

    public function finish(int $id, SyncResult $result): void
    {
        $status = $result->ok
            ? self::SUCCESS
            : ($result->skipped ? self::SKIPPED : self::FAILED);
        $error = $result->ok ? null : ($result->error !== '' ? $result->error : null);

        $this->db->execute(
            'UPDATE registrar_sync_jobs SET status = ?, finished_at = ?, domain_count = ?,
                missing_expiry_count = ?, duration_ms = ?, error = ?
             WHERE id = ?',
            [
                $status,
                $this->clock->now()->format('Y-m-d H:i:s'),
                $result->count,
                $result->missingExpiry,
                $result->durationMs,
                $error,
                $id,
            ]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM registrar_sync_jobs WHERE id = ?', [$id]);
    }

    /**
     * @return array<string, array<string, mixed>> keyed by provider
     */
    public function latestByProvider(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT job.* FROM registrar_sync_jobs job
             INNER JOIN (
                SELECT provider, account, MAX(id) AS id
                FROM registrar_sync_jobs
                GROUP BY provider, account
             ) latest ON latest.id = job.id'
        );

        $latest = [];
        foreach ($rows as $row) {
            $latest[(string) $row['provider']] = $row;
        }

        return $latest;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function activeJobs(): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM registrar_sync_jobs WHERE status IN (?, ?) ORDER BY id ASC',
            [self::PENDING, self::RUNNING]
        );
    }

    /**
     * Jobs that finished since the given moment, used to build the notification
     * shown when a background batch completes.
     *
     * @return list<array<string, mixed>>
     */
    public function finishedSince(int $seconds = 600): array
    {
        $cutoff = $this->clock->now()->modify('-' . max(1, $seconds) . ' seconds')->format('Y-m-d H:i:s');

        return $this->db->fetchAll(
            'SELECT * FROM registrar_sync_jobs
             WHERE status IN (?, ?, ?) AND finished_at IS NOT NULL AND finished_at >= ?
             ORDER BY id ASC',
            [self::SUCCESS, self::FAILED, self::SKIPPED, $cutoff]
        );
    }

    /**
     * Mark jobs left behind by a crashed or restarted PHP-FPM worker as failed,
     * otherwise they would block future syncs forever. A running job whose
     * per-provider lock file is still held is genuinely alive, no matter how
     * long it has been running.
     */
    public function recoverStale(): int
    {
        $now = $this->clock->now();
        $stamp = $now->format('Y-m-d H:i:s');
        $recovered = 0;
        $running = $this->db->fetchAll(
            'SELECT id, provider, account, started_at FROM registrar_sync_jobs WHERE status = ?',
            [self::RUNNING]
        );

        $stillRunning = 0;
        foreach ($running as $job) {
            $startedAt = null;
            if (!empty($job['started_at'])) {
                try {
                    $startedAt = new \DateTimeImmutable((string) $job['started_at'], new \DateTimeZone('UTC'));
                } catch (\Throwable) {
                    $startedAt = null;
                }
            }

            $age = $startedAt !== null ? $now->getTimestamp() - $startedAt->getTimestamp() : PHP_INT_MAX;
            if ($age >= self::RUNNING_STALE_MINUTES * 60 && !$this->providerIsLocked((string) $job['provider'])) {
                $recovered += $this->db->affected(
                    'UPDATE registrar_sync_jobs SET status = ?, finished_at = ?, error = ? WHERE id = ? AND status = ?',
                    [self::FAILED, $stamp, 'The sync was interrupted before it finished.', (int) $job['id'], self::RUNNING]
                );
                // Release the provider lock state left by the dead worker so
                // the next sync can start immediately instead of waiting for
                // the 10-minute lock window to expire.
                $this->db->execute(
                    'UPDATE registrar_sync_state SET is_running = 0, locked_until = NULL
                     WHERE provider = ? AND account = ?',
                    [(string) $job['provider'], (string) ($job['account'] ?? 'default')]
                );
                continue;
            }

            $stillRunning++;
        }

        if ($stillRunning === 0) {
            $recovered += $this->db->affected(
                'UPDATE registrar_sync_jobs SET status = ?, finished_at = ?, error = ?
                 WHERE status = ? AND requested_at < ?',
                [
                    self::FAILED,
                    $stamp,
                    'The sync was never started.',
                    self::PENDING,
                    $now->modify('-' . self::PENDING_STALE_MINUTES . ' minutes')->format('Y-m-d H:i:s'),
                ]
            );
        }

        return $recovered;
    }

    /**
     * True when another PHP process currently holds the provider sync lock.
     */
    private function providerIsLocked(string $provider): bool
    {
        if ($this->root === '') {
            return false;
        }

        $path = rtrim($this->root, '/') . '/var/registrar-sync-'
            . preg_replace('/[^a-z0-9_-]/', '', strtolower($provider)) . '.lock';
        if (!is_file($path)) {
            return false;
        }

        $handle = @fopen($path, 'c');
        if ($handle === false) {
            return false;
        }

        $free = flock($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
            fclose($handle);

            return false;
        }

        fclose($handle);

        return true;
    }

    /**
     * @return array{ok: int, failed: int, skipped: int}
     */
    public static function summarize(array $jobs): array
    {
        $summary = ['ok' => 0, 'failed' => 0, 'skipped' => 0];
        foreach ($jobs as $job) {
            $status = (string) ($job['status'] ?? '');
            if ($status === self::SUCCESS) {
                $summary['ok']++;
            } elseif ($status === self::FAILED) {
                $summary['failed']++;
            } elseif ($status === self::SKIPPED) {
                $summary['skipped']++;
            }
        }

        return $summary;
    }
}
