<?php

declare(strict_types=1);

namespace DomainSolutions\Settings;

use DomainSolutions\Db\Database;
use DomainSolutions\Security\Crypto;
use RuntimeException;

final class SettingsRepository
{
    /** @var array<string, string|null>|null */
    private ?array $cache = null;

    public function __construct(private Database $db)
    {
    }

    /**
     * @return array<string, string>
     */
    public static function defaults(): array
    {
        return [
            'default_locale' => 'en-US',
            'default_theme' => 'system',
            'alerts_enabled' => '0',
            'alert_recipients' => '',
            'alert_domain_days' => '30,14,7,3,1',
            'alert_ddns_silent_hours' => '48',
            'alert_repeat_hours' => '24',
            'alert_expired_repeat_days' => '7',
            'smtp_host' => '',
            'smtp_port' => '587',
            'smtp_encryption' => 'tls',
            'smtp_username' => '',
            'smtp_password' => '',
            'smtp_from_email' => '',
            'smtp_from_name' => 'Domain Solutions',
            'api_enabled' => '0',
            'api_rate_limit_per_minute' => '120',
            'api_log_retention_days' => '30',
            'registrar_sync_enabled' => '0',
            'registrar_sync_interval_hours' => '24',
            'registrar_rdap_delay_seconds' => '5',
            'rdap_max_concurrency' => '2',
            'rdap_queue_wait_ms' => '500',
            'rdap_cache_ttl_seconds' => '300',
            'rdap_timeout_seconds' => '8',
        ];
    }

    public function ensureDefaults(): void
    {
        foreach (self::defaults() as $key => $value) {
            $this->db->execute(
                'INSERT INTO settings (setting_key, setting_value, is_secret) VALUES (?, ?, 0)
                 ON DUPLICATE KEY UPDATE setting_key = VALUES(setting_key)',
                [$key, $value]
            );
        }
        $this->cache = null;
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $all = $this->all();

        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->get($key);

        return $value === null ? $default : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function int(string $key, int $default): int
    {
        $value = $this->get($key);

        return ($value !== null && is_numeric($value)) ? (int) $value : $default;
    }

    /**
     * @return list<int>
     */
    public function intList(string $key, string $default = ''): array
    {
        $raw = $this->get($key, $default) ?? '';
        $values = array_map('intval', preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $values = array_values(array_unique(array_filter($values, static fn (int $v): bool => $v >= 0)));
        rsort($values);

        return $values;
    }

    public function set(string $key, ?string $value, bool $secret = false): void
    {
        if (!preg_match('/^[a-z0-9_]{2,80}$/', $key)) {
            throw new RuntimeException('Invalid setting key.');
        }

        $this->db->execute(
            'INSERT INTO settings (setting_key, setting_value, is_secret) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_secret = VALUES(is_secret)',
            [$key, $value, $secret ? 1 : 0]
        );
        $this->cache = null;
    }

    public function setSecret(string $key, string $value): void
    {
        if ($value === '') {
            $this->set($key, '', true);
            return;
        }
        if (!Crypto::isConfigured()) {
            throw new RuntimeException('APP_SECRET is required before storing a secret.');
        }
        $this->set($key, Crypto::encrypt($value), true);
    }

    public function secret(string $key, ?string $default = null): ?string
    {
        $raw = $this->get($key);
        if ($raw === null || $raw === '') {
            return $default;
        }

        return Crypto::decrypt($raw);
    }

    /**
     * @return array<string, string|null>
     */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $this->cache = [];
        foreach ($this->db->fetchAll('SELECT setting_key, setting_value FROM settings') as $row) {
            $this->cache[(string) $row['setting_key']] = $row['setting_value'] === null ? null : (string) $row['setting_value'];
        }

        return $this->cache;
    }

    public function forget(): void
    {
        $this->cache = null;
    }
}
