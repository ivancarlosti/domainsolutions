<?php

declare(strict_types=1);

namespace DomainSolutions\Dns;

use Aws\Exception\AwsException;
use Aws\Route53\Route53Client;
use RuntimeException;

final class AwsRoute53Provider implements DnsProviderInterface
{
    private ?Route53Client $client = null;

    /**
     * @param array{region: string, access_key_id: string, secret_access_key: string} $credentials
     */
    public function __construct(private array $credentials)
    {
    }

    public function upsert(string $zoneId, string $fqdn, string $type, string $value, int $ttl): void
    {
        $this->change('UPSERT', $zoneId, $fqdn, $type, $value, $ttl);
    }

    public function delete(string $zoneId, string $fqdn, string $type, string $value, int $ttl): void
    {
        $this->change('DELETE', $zoneId, $fqdn, $type, $value, $ttl);
    }

    public function test(string $zoneId): void
    {
        try {
            $this->client()->listResourceRecordSets([
                'HostedZoneId' => $zoneId,
                'MaxItems' => '1',
            ]);
        } catch (AwsException $e) {
            throw new RuntimeException($this->safeError($e));
        }
    }

    private function change(string $action, string $zoneId, string $fqdn, string $type, string $value, int $ttl): void
    {
        $name = rtrim($fqdn, '.') . '.';
        try {
            $this->client()->changeResourceRecordSets([
                'HostedZoneId' => $zoneId,
                'ChangeBatch' => [
                    'Changes' => [[
                        'Action' => $action,
                        'ResourceRecordSet' => [
                            'Name' => $name,
                            'Type' => $type,
                            'TTL' => max(1, $ttl),
                            'ResourceRecords' => [['Value' => $value]],
                        ],
                    ]],
                ],
            ]);
        } catch (AwsException $e) {
            throw new RuntimeException($this->safeError($e));
        }
    }

    private function client(): Route53Client
    {
        if ($this->client === null) {
            $this->client = new Route53Client([
                'version' => 'latest',
                'region' => $this->credentials['region'],
                'credentials' => [
                    'key' => $this->credentials['access_key_id'],
                    'secret' => $this->credentials['secret_access_key'],
                ],
            ]);
        }

        return $this->client;
    }

    private function safeError(AwsException $e): string
    {
        $message = $e->getAwsErrorMessage() ?: $e->getMessage();
        $message = preg_replace('/https?:\/\/\S+/', '[endpoint]', (string) $message) ?? 'Route 53 request failed';

        return 'Route 53: ' . $message;
    }
}
