<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DomainSolutions\Db\Database;
use DomainSolutions\Support\Clock;

final class RegistrarRepository
{
    /**
     * Columns the UI is allowed to sort by. The key is the public `sort` value,
     * the value is the SQL column. `days_left` maps to the expiry date.
     *
     * @var array<string, string>
     */
    private const SORT_COLUMNS = [
        'provider' => 'provider',
        'domain' => 'domain',
        'expires' => 'expires_at',
        'days_left' => 'expires_at',
        'auto_renew' => 'auto_renew',
        'locked' => 'locked',
        'nameservers' => 'nameservers',
        'last_seen' => 'last_seen_at',
    ];

    public function __construct(private Database $db, private Clock $clock)
    {
    }

    /**
     * @return array{0: string, 1: string} validated [sort, direction]
     */
    public function normalizeSort(string $sort, string $dir): array
    {
        $sort = strtolower(trim($sort));
        if (!isset(self::SORT_COLUMNS[$sort])) {
            return ['', 'asc'];
        }

        return [$sort, strtolower(trim($dir)) === 'desc' ? 'desc' : 'asc'];
    }

    public function upsert(RegistrarDomain $domain): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO registrar_domains
                (provider, account, provider_domain_id, domain, status, provider_status, registry_statuses,
                 renewal_mode, expires_at, renewal_at, auto_renew, locked, nameservers, is_present,
                 first_seen_at, last_seen_at, last_synced_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                provider_domain_id = VALUES(provider_domain_id),
                status = VALUES(status),
                provider_status = VALUES(provider_status),
                registry_statuses = VALUES(registry_statuses),
                renewal_mode = VALUES(renewal_mode),
                expires_at = VALUES(expires_at),
                renewal_at = VALUES(renewal_at),
                auto_renew = VALUES(auto_renew),
                locked = VALUES(locked),
                nameservers = VALUES(nameservers),
                is_present = 1,
                last_seen_at = VALUES(last_seen_at),
                last_synced_at = VALUES(last_synced_at)',
            [
                $domain->provider,
                $domain->account,
                $domain->providerDomainId,
                strtolower($domain->domain),
                $domain->status->value,
                $domain->providerStatus,
                $domain->registryStatuses !== [] ? implode(',', $domain->registryStatuses) : null,
                $domain->renewalMode,
                $domain->expiresAt?->format('Y-m-d H:i:s'),
                $domain->renewalAt?->format('Y-m-d H:i:s'),
                $domain->autoRenew === null ? null : ($domain->autoRenew ? 1 : 0),
                $domain->locked === null ? null : ($domain->locked ? 1 : 0),
                $domain->nameservers !== [] ? implode(',', $domain->nameservers) : null,
                $now,
                $now,
                $now,
            ]
        );
    }

    /**
     * @param list<RegistrarDomain> $domains
     * @param list<string> $seenDomains
     */
    public function upsertManyAndPrune(string $provider, string $account, array $domains, array $seenDomains): void
    {
        $this->db->transaction(function () use ($provider, $account, $domains, $seenDomains): void {
            foreach ($domains as $domain) {
                $this->upsert($domain);
            }
            $this->prune($provider, $account, $seenDomains);
        });
    }

    /**
     * Soft-delete domains that a successful sync did not return.
     *
     * @param list<string> $seenDomains
     */
    public function prune(string $provider, string $account, array $seenDomains): void
    {
        $seenDomains = array_values(array_unique(array_map('strtolower', $seenDomains)));
        if ($seenDomains === []) {
            $this->db->execute(
                'UPDATE registrar_domains SET is_present = 0 WHERE provider = ? AND account = ? AND is_present = 1',
                [$provider, $account]
            );
            return;
        }

        $placeholders = implode(',', array_fill(0, count($seenDomains), '?'));
        $params = [$provider, $account, ...$seenDomains];
        $this->db->execute(
            "UPDATE registrar_domains SET is_present = 0
             WHERE provider = ? AND account = ? AND is_present = 1 AND domain NOT IN ({$placeholders})",
            $params
        );
    }

    /**
     * @param array{provider?: string, status?: string, days?: int, search?: string} $filters
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function paginate(
        array $filters,
        int $page,
        int $perPage = 50,
        bool $includeMissing = false,
        string $sort = '',
        string $dir = 'asc'
    ): array {
        $where = $includeMissing ? [] : ['is_present = 1'];
        $params = [];
        if (!empty($filters['provider'])) {
            $where[] = 'provider = ?';
            $params[] = $filters['provider'];
        }
        if (!empty($filters['status'])) {
            $where[] = 'status = ?';
            $params[] = $filters['status'];
        }
        if (!empty($filters['search'])) {
            $where[] = 'domain LIKE ?';
            $params[] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['days']) && $filters['days'] > 0) {
            $cutoff = $this->clock->now()->modify('+' . $filters['days'] . ' days')->format('Y-m-d H:i:s');
            $where[] = 'expires_at IS NOT NULL AND expires_at >= ? AND expires_at <= ?';
            $params[] = $this->clock->now()->format('Y-m-d H:i:s');
            $params[] = $cutoff;
        }

        $whereSql = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
        $total = (int) ($this->db->scalar('SELECT COUNT(*) FROM registrar_domains' . $whereSql, $params) ?? 0);

        [$sort, $dir] = $this->normalizeSort($sort, $dir);
        if ($sort !== '') {
            // NULL values always sort last, in both directions.
            $direction = $dir === 'desc' ? 'DESC' : 'ASC';
            $order = 'is_present ASC, ' . self::SORT_COLUMNS[$sort] . ' IS NULL ASC, '
                . self::SORT_COLUMNS[$sort] . ' ' . $direction . ', domain ASC';
        } else {
            $order = 'is_present ASC, expires_at IS NULL, expires_at ASC, domain ASC';
        }

        $offset = max(0, ($page - 1) * $perPage);
        $rows = $this->db->fetchAll(
            'SELECT * FROM registrar_domains' . $whereSql
            . ' ORDER BY ' . $order . ' LIMIT ? OFFSET ?',
            [...$params, $perPage, $offset]
        );

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByDomain(string $domain): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM registrar_domains WHERE domain = ? AND is_present = 1',
            [strtolower($domain)]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByProviderDomain(string $provider, string $account, string $domain): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM registrar_domains WHERE provider = ? AND account = ? AND domain = ?',
            [$provider, $account, strtolower($domain)]
        );
    }

    /**
     * Manually maintained registries (Registro.br) store the expected RDAP entity
     * handle next to the domain. Re-adding a domain only changes the handle;
     * the next verification decides whether it is present.
     */
    public function addManual(string $provider, string $account, string $domain, string $expectedHandle): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO registrar_domains
                (provider, account, domain, expected_handle, status, is_present, first_seen_at, last_seen_at)
             VALUES (?, ?, ?, ?, ?, 0, ?, ?)
             ON DUPLICATE KEY UPDATE
                is_present = IF(expected_handle = VALUES(expected_handle), is_present, 0),
                expected_handle = VALUES(expected_handle)',
            [$provider, $account, strtolower($domain), $expectedHandle, DomainStatus::Unknown->value, $now, $now]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function manualDomains(string $provider, string $account): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM registrar_domains
             WHERE provider = ? AND account = ? AND expected_handle IS NOT NULL
             ORDER BY domain ASC',
            [$provider, $account]
        );
    }

    public function countManual(string $provider, string $account): int
    {
        return (int) ($this->db->scalar(
            'SELECT COUNT(*) FROM registrar_domains WHERE provider = ? AND account = ? AND expected_handle IS NOT NULL',
            [$provider, $account]
        ) ?? 0);
    }

    public function markMissing(string $provider, string $account, string $domain): void
    {
        $this->db->execute(
            'UPDATE registrar_domains SET is_present = 0, last_synced_at = ?
             WHERE provider = ? AND account = ? AND domain = ?',
            [$this->clock->now()->format('Y-m-d H:i:s'), $provider, $account, strtolower($domain)]
        );
    }

    /**
     * Only rows that are no longer returned by their provider may be deleted.
     * Present/owned domains must be removed at the registrar first.
     */
    public function deleteMissing(int $id): bool
    {
        return $this->db->affected(
            'DELETE FROM registrar_domains WHERE id = ? AND is_present = 0',
            [$id]
        ) > 0;
    }

    /**
     * @return array{total: int, expiring: int, expired: int, providers: int, missing: int}
     */
    public function counts(int $expiringDays = 30): array
    {
        $now = $this->clock->now();
        $cutoff = $now->modify('+' . $expiringDays . ' days');

        return [
            'total' => (int) ($this->db->scalar('SELECT COUNT(*) FROM registrar_domains WHERE is_present = 1') ?? 0),
            'expiring' => (int) ($this->db->scalar(
                'SELECT COUNT(*) FROM registrar_domains WHERE is_present = 1 AND expires_at >= ? AND expires_at <= ?',
                [$now->format('Y-m-d H:i:s'), $cutoff->format('Y-m-d H:i:s')]
            ) ?? 0),
            'expired' => (int) ($this->db->scalar(
                'SELECT COUNT(*) FROM registrar_domains WHERE is_present = 1 AND expires_at IS NOT NULL AND expires_at < ?',
                [$now->format('Y-m-d H:i:s')]
            ) ?? 0),
            'providers' => (int) ($this->db->scalar('SELECT COUNT(DISTINCT provider) FROM registrar_domains WHERE is_present = 1') ?? 0),
            'missing' => (int) ($this->db->scalar('SELECT COUNT(*) FROM registrar_domains WHERE is_present = 0') ?? 0),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forAlerts(): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM registrar_domains WHERE is_present = 1 AND expires_at IS NOT NULL ORDER BY expires_at ASC'
        );
    }


    public function syncState(string $provider, string $account): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM registrar_sync_state WHERE provider = ? AND account = ?',
            [$provider, $account]
        );
    }

    public function markRunning(string $provider, string $account, int $lockSeconds = 600): void
    {
        $now = $this->clock->now();
        $lockedUntil = $now->modify('+' . $lockSeconds . ' seconds')->format('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO registrar_sync_state (provider, account, is_running, locked_until, last_started_at)
             VALUES (?, ?, 1, ?, ?)
             ON DUPLICATE KEY UPDATE is_running = 1, locked_until = VALUES(locked_until), last_started_at = VALUES(last_started_at)',
            [$provider, $account, $lockedUntil, $now->format('Y-m-d H:i:s')]
        );
    }

    public function markSuccess(string $provider, string $account, int $count, int $missingExpiry, int $durationMs): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $this->db->execute(
            'UPDATE registrar_sync_state SET is_running = 0, locked_until = NULL, last_finished_at = ?,
                last_success_at = ?, last_error = NULL, last_domain_count = ?, last_missing_expiry_count = ?,
                last_duration_ms = ? WHERE provider = ? AND account = ?',
            [$now, $now, $count, $missingExpiry, $durationMs, $provider, $account]
        );
    }

    public function markFailure(string $provider, string $account, string $error, int $durationMs): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $this->db->execute(
            'UPDATE registrar_sync_state SET is_running = 0, locked_until = NULL, last_finished_at = ?,
                last_error = ?, last_duration_ms = ? WHERE provider = ? AND account = ?',
            [$now, mb_substr($error, 0, 2000), $durationMs, $provider, $account]
        );
    }

    public function isLocked(string $provider, string $account): bool
    {
        $state = $this->syncState($provider, $account);
        if ($state === null || (int) $state['is_running'] !== 1) {
            return false;
        }

        return $state['locked_until'] !== null
            && new \DateTimeImmutable((string) $state['locked_until']) > $this->clock->now();
    }
}

