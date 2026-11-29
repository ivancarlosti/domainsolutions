<?php

declare(strict_types=1);

namespace DomainSolutions\Ddns;

use DomainSolutions\Dns\AwsCredentialsRepository;
use DomainSolutions\Dns\AwsRoute53Provider;
use DomainSolutions\Security\RateLimiter;
use DomainSolutions\Support\Logger;
use RuntimeException;

final class DdnsService
{
    public function __construct(
        private DdnsRepository $entries,
        private AwsCredentialsRepository $credentials,
        private RateLimiter $limiter
    ) {
    }

    public function update(string $hostname, string $ip, ?string $password, string $clientIp): UpdateResult
    {
        if ($this->limiter->tooMany($clientIp)) {
            return UpdateResult::abuse();
        }

        $host = ApprovedFqdn::normalizeHostname($hostname);
        if ($host === null) {
            return UpdateResult::notFqdn();
        }

        if ($password === null || $password === '') {
            $this->limiter->record($clientIp);
            return UpdateResult::badAuth();
        }

        $entry = $this->entries->findByFqdn($host);
        if ($entry === null) {
            $this->limiter->record($clientIp);
            return UpdateResult::badAuth();
        }

        $hash = $entry['password_hash'] ?? null;
        $valid = is_string($hash) && $hash !== '' && password_verify($password, $hash);
        if (!$valid) {
            $valid = $this->entries->migrateLegacyPassword($entry, $password);
        }
        if (!$valid) {
            $this->limiter->record($clientIp);
            return UpdateResult::badAuth();
        }

        if ((int) ($entry['enabled'] ?? 0) !== 1) {
            return UpdateResult::badAuth();
        }

        $isV4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $isV6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        if (!$isV4 && !$isV6) {
            return UpdateResult::dnsError('Invalid IP address.');
        }

        $type = strtoupper((string) ($entry['record_type'] ?? 'A'));
        if (!in_array($type, ['A', 'AAAA'], true)) {
            $type = 'A';
        }
        if (($type === 'A' && !$isV4) || ($type === 'AAAA' && !$isV6)) {
            return UpdateResult::dnsError('IP version does not match the configured record type.');
        }

        try {
            $credentials = $this->credentials->get();
        } catch (RuntimeException $e) {
            Logger::log('error', 'DDNS credentials unavailable', ['error' => $e->getMessage()]);
            return UpdateResult::dnsError('DNS service is not configured.');
        }

        if ($credentials === null) {
            return UpdateResult::dnsError('DNS service is not configured.');
        }

        if (!ApprovedFqdn::matches($host, $credentials['approved_fqdn'])) {
            $this->limiter->record($clientIp);
            return UpdateResult::badAuth();
        }

        $currentIp = $entry['last_ip'] ?? $entry['last_ipv4'] ?? null;
        if ($currentIp === $ip) {
            $this->entries->touchSeen((int) $entry['id'], $ip);
            return UpdateResult::unchanged();
        }

        try {
            $provider = new AwsRoute53Provider($credentials);
            $provider->upsert($credentials['hosted_zone_id'], $host, $type, $ip, (int) $entry['ttl']);
            $this->entries->updateRecord((int) $entry['id'], $ip, $type);
            $this->entries->log((int) $entry['id'], 'update', $clientIp, 'Updated ' . $type . ' to ' . $ip);
            $this->limiter->clear($clientIp);
        } catch (\Throwable $e) {
            Logger::log('error', 'DDNS update failed', ['host' => $host, 'error' => $e->getMessage()]);
            $this->entries->log((int) $entry['id'], 'error', $clientIp, 'DNS update failed: ' . $e->getMessage());
            return UpdateResult::dnsError('DNS update failed.');
        }

        return UpdateResult::good();
    }


    public function createEntry(
        string $fqdn,
        string $password,
        string $ip,
        string $type,
        int $ttl,
        string $description,
        string $clientIp
    ): int {
        $host = ApprovedFqdn::normalizeHostname($fqdn);
        if ($host === null) {
            throw new RuntimeException('Enter a valid fully qualified domain name.');
        }
        if (strlen($password) < 8) {
            throw new RuntimeException('The DDNS password must have at least 8 characters.');
        }
        $type = $this->validType($type);
        $this->validateIpForType($ip, $type);
        if ($ttl < 30 || $ttl > 86400) {
            throw new RuntimeException('TTL must be between 30 and 86400 seconds.');
        }
        if ($this->entries->findByFqdn($host) !== null) {
            throw new RuntimeException('A DDNS entry with this FQDN already exists.');
        }

        $credentials = $this->requireCredentials();
        if (!ApprovedFqdn::matches($host, $credentials['approved_fqdn'])) {
            throw new RuntimeException(sprintf(
                'The FQDN "%s" is not covered by the approved FQDN patterns (%s).',
                $host,
                trim((string) $credentials['approved_fqdn'])
            ));
        }

        $provider = new AwsRoute53Provider($credentials);
        $provider->upsert($credentials['hosted_zone_id'], $host, $type, $ip, $ttl);
        $id = $this->entries->create($host, $password, $ip, $type, $ttl, $description);
        $this->entries->log($id, 'add', $clientIp, 'Created ' . $type . ' record for ' . $ip);

        return $id;
    }

    public function updateEntry(int $id, string $ip, string $type, int $ttl, string $description, string $clientIp): void
    {
        $entry = $this->entries->find($id);
        if ($entry === null) {
            throw new RuntimeException('DDNS entry not found.');
        }
        $type = $this->validType($type);
        $this->validateIpForType($ip, $type);
        if ($ttl < 30 || $ttl > 86400) {
            throw new RuntimeException('TTL must be between 30 and 86400 seconds.');
        }

        $credentials = $this->requireCredentials();
        if (!ApprovedFqdn::matches((string) $entry['ddns_fqdn'], $credentials['approved_fqdn'])) {
            throw new RuntimeException(sprintf(
                'The FQDN "%s" is no longer covered by the approved FQDN patterns (%s).',
                (string) $entry['ddns_fqdn'],
                trim((string) $credentials['approved_fqdn'])
            ));
        }

        $provider = new AwsRoute53Provider($credentials);
        $provider->upsert($credentials['hosted_zone_id'], (string) $entry['ddns_fqdn'], $type, $ip, $ttl);
        $this->entries->updateDnsRecord($id, $ip, $type);
        $this->entries->updateDetails($id, $ttl, $description, $type);
        $this->entries->log($id, 'update', $clientIp, 'Manual update to ' . $ip . ' (' . $type . ', TTL ' . $ttl . ')');
    }

    public function deleteEntry(int $id, string $clientIp): void
    {
        $entry = $this->entries->find($id);
        if ($entry === null) {
            return;
        }

        $credentials = $this->requireCredentials();
        $lastIp = $entry['last_ip'] ?? $entry['last_ipv4'] ?? null;
        if (is_string($lastIp) && $lastIp !== '') {
            $type = $this->validType((string) ($entry['record_type'] ?? 'A'));
            $provider = new AwsRoute53Provider($credentials);
            $provider->delete(
                $credentials['hosted_zone_id'],
                (string) $entry['ddns_fqdn'],
                $type,
                $lastIp,
                (int) ($entry['ttl'] ?? 300)
            );
        }

        $this->entries->log($id, 'delete', $clientIp, 'Deleted DDNS entry');
        $this->entries->delete($id);
    }

    public function resetPassword(int $id, string $password): void
    {
        if (strlen($password) < 8) {
            throw new RuntimeException('The DDNS password must have at least 8 characters.');
        }
        $this->entries->setPassword($id, $password);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function testAws(): array
    {
        try {
            $credentials = $this->requireCredentials();
            (new AwsRoute53Provider($credentials))->test($credentials['hosted_zone_id']);

            return ['ok' => true, 'message' => 'Route 53 accepted the credentials.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    private function requireCredentials(): array
    {
        $credentials = $this->credentials->get();
        if ($credentials === null) {
            throw new RuntimeException('AWS credentials are not configured.');
        }

        return $credentials;
    }

    private function validType(string $type): string
    {
        $type = strtoupper(trim($type));

        return in_array($type, ['A', 'AAAA'], true) ? $type : 'A';
    }

    private function validateIpForType(string $ip, string $type): void
    {
        $flag = $type === 'AAAA' ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;
        if (filter_var($ip, FILTER_VALIDATE_IP, $flag) === false) {
            throw new RuntimeException('Enter a valid ' . ($type === 'AAAA' ? 'IPv6' : 'IPv4') . ' address.');
        }
    }
}
