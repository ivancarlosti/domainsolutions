<?php

declare(strict_types=1);

namespace DomainSolutions\Dns;

use DomainSolutions\Db\Database;
use DomainSolutions\Security\Crypto;
use RuntimeException;

final class AwsCredentialsRepository
{
    public function __construct(private Database $db)
    {
    }

    /**
     * @return array{id: int, region: string, access_key_id: string, secret_access_key: string, hosted_zone_id: string, approved_fqdn: string}|null
     */
    public function get(): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT id, region, access_key_id, secret_access_key, hosted_zone_id, approved_fqdn FROM aws_credentials ORDER BY id LIMIT 1'
        );
        if ($row === null) {
            return null;
        }

        $secret = Crypto::decrypt((string) $row['secret_access_key']);
        if ($secret === null) {
            throw new RuntimeException('The AWS secret could not be decrypted. Check APP_SECRET.');
        }

        return [
            'id' => (int) $row['id'],
            'region' => (string) $row['region'],
            'access_key_id' => (string) $row['access_key_id'],
            'secret_access_key' => $secret,
            'hosted_zone_id' => (string) $row['hosted_zone_id'],
            'approved_fqdn' => (string) $row['approved_fqdn'],
        ];
    }

    /**
     * @param array{region: string, access_key_id: string, secret_access_key: string, hosted_zone_id: string, approved_fqdn: string} $data
     */
    public function save(array $data): void
    {
        if (!Crypto::isConfigured()) {
            throw new RuntimeException('Set APP_SECRET before saving AWS credentials.');
        }

        $existing = $this->db->fetchOne('SELECT id FROM aws_credentials ORDER BY id LIMIT 1');
        $encrypted = Crypto::encrypt($data['secret_access_key']);

        if ($existing !== null) {
            $this->db->execute(
                'UPDATE aws_credentials SET region = ?, access_key_id = ?, secret_access_key = ?, hosted_zone_id = ?, approved_fqdn = ? WHERE id = ?',
                [
                    $data['region'],
                    $data['access_key_id'],
                    $encrypted,
                    $data['hosted_zone_id'],
                    $data['approved_fqdn'],
                    (int) $existing['id'],
                ]
            );
            return;
        }

        $this->db->execute(
            'INSERT INTO aws_credentials (region, access_key_id, secret_access_key, hosted_zone_id, approved_fqdn) VALUES (?, ?, ?, ?, ?)',
            [$data['region'], $data['access_key_id'], $encrypted, $data['hosted_zone_id'], $data['approved_fqdn']]
        );
    }

    public function hasCredentials(): bool
    {
        return (int) ($this->db->scalar('SELECT COUNT(*) FROM aws_credentials') ?? 0) > 0;
    }
}
