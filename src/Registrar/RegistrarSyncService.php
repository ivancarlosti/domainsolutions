<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DomainSolutions\Settings\SettingsRepository;
use DomainSolutions\Support\Clock;
use DomainSolutions\Support\Logger;
use Throwable;

final class RegistrarSyncService
{
    public function __construct(
        private RegistrarRepository $repository,
        private RegistrarPool $pool,
        private string $root,
        private ?SettingsRepository $settings = null,
        private ?Clock $clock = null,
        private ?RegistrarSyncQueue $queue = null
    ) {
    }

    /**
     * Run every queued job. Each job is claimed atomically so two web workers
     * cannot run the same provider sync twice.
     *
     * @return list<SyncResult>
     */
    public function processQueue(): array
    {
        if ($this->queue === null) {
            throw new \RuntimeException('The registrar sync queue is not configured.');
        }

        $this->queue->recoverStale();

        $results = [];
        foreach ($this->queue->pendingIds() as $id) {
            if (!$this->queue->claim($id)) {
                continue;
            }

            $job = $this->queue->find($id);
            if ($job === null) {
                continue;
            }

            $result = $this->sync((string) $job['provider']);
            $this->queue->finish($id, $result);
            $results[] = $result;
        }

        return $results;
    }

    public function sync(string $provider): SyncResult
    {
        $registrar = $this->pool->get($provider);
        if ($registrar === null) {
            return SyncResult::failure($provider, 'Unknown registrar provider.');
        }
        if (!$registrar->configured()) {
            return SyncResult::skipped($provider, 'Provider is not configured.');
        }

        $account = $registrar->account();
        if ($this->repository->isLocked($provider, $account)) {
            return SyncResult::skipped($provider, 'A sync for this provider is already running.');
        }

        try {
            $lock = $this->acquireLock($provider);
        } catch (\Throwable $e) {
            return SyncResult::failure($provider, $this->safeMessage($e->getMessage()));
        }
        if ($lock === null) {
            return SyncResult::skipped($provider, 'A sync for this provider is already running.');
        }

        $start = hrtime(true);
        try {
            $this->repository->markRunning($provider, $account);
            $domains = $registrar->fetchDomains();
            $state = $this->repository->syncState($provider, $account);
            $previousCount = (int) ($state['last_domain_count'] ?? 0);
            // Registro.br is RDAP-verified and may legitimately return no owned
            // domains, which marks the manual entries as missing instead of
            // treating the result as a provider failure.
            if ($domains === [] && $previousCount > 0 && $provider !== NicBrRegistrar::PROVIDER) {
                throw new RegistrarException('Provider returned no domains; previous data was kept.');
            }

            $unique = [];
            foreach ($domains as $domain) {
                $unique[strtolower($domain->domain)] = $domain;
            }
            $domains = array_values($unique);
            $missingExpiry = count(array_filter($domains, static fn (RegistrarDomain $d): bool => $d->expiresAt === null));
            $seen = array_keys($unique);

            $this->repository->upsertManyAndPrune($provider, $account, $domains, $seen);
            $duration = (int) round((hrtime(true) - $start) / 1_000_000);
            $this->repository->markSuccess($provider, $account, count($domains), $missingExpiry, $duration);

            return SyncResult::success($provider, count($domains), $missingExpiry, $duration);
        } catch (\Throwable $e) {
            $duration = (int) round((hrtime(true) - $start) / 1_000_000);
            $message = $this->safeMessage($e->getMessage());
            $this->repository->markFailure($provider, $account, $message, $duration);
            Logger::log('error', 'Registrar sync failed', ['provider' => $provider, 'error' => $message]);

            return SyncResult::failure($provider, $message, $duration);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @return list<SyncResult>
     */
    public function syncAll(): array
    {
        $results = [];
        foreach ($this->pool->configured() as $provider => $registrar) {
            $results[] = $this->sync($provider);
        }

        return $results;
    }

    /**
     * Providers whose last successful sync is older than the configured
     * interval. Returns an empty list when automatic sync is disabled.
     *
     * @return list<string>
     */
    public function dueProviders(): array
    {
        if ($this->settings === null || !$this->settings->bool('registrar_sync_enabled', false)) {
            return [];
        }

        $hours = max(1, $this->settings->int('registrar_sync_interval_hours', 24));
        $cutoff = $this->now()->modify('-' . $hours . ' hours');
        $due = [];
        foreach ($this->pool->configured() as $provider => $registrar) {
            $state = $this->repository->syncState($provider, $registrar->account());
            $lastSuccess = $state['last_success_at'] ?? null;
            if (!is_string($lastSuccess) || $lastSuccess === '') {
                $due[] = $provider;
                continue;
            }
            try {
                if (new \DateTimeImmutable($lastSuccess) <= $cutoff) {
                    $due[] = $provider;
                }
            } catch (Throwable) {
                $due[] = $provider;
            }
        }

        return $due;
    }

    /**
     * @return list<SyncResult>
     */
    public function syncDue(): array
    {
        $results = [];
        foreach ($this->dueProviders() as $provider) {
            $results[] = $this->sync($provider);
        }

        return $results;
    }

    private function now(): \DateTimeImmutable
    {
        return ($this->clock ?? new Clock())->now();
    }

    /**
     * @return resource|null
     */
    private function acquireLock(string $provider)
    {
        $dir = rtrim($this->root, '/') . '/var';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not create the runtime directory.');
        }
        $handle = fopen($dir . '/registrar-sync-' . preg_replace('/[^a-z0-9_-]/', '', strtolower($provider)) . '.lock', 'c');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }

        return $handle;
    }

    private function safeMessage(string $message): string
    {
        $message = preg_replace('#https?://\S+#', '[endpoint]', $message) ?? $message;
        $message = preg_replace('/(password|token|api[_-]?key)\s*[=:]\s*\S+/i', '$1=[redacted]', $message) ?? $message;

        return mb_substr($message, 0, 500);
    }
}
