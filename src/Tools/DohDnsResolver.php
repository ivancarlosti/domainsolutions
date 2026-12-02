<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

use DomainSolutions\Http\HttpClientInterface;

/**
 * Resolves through a DNS-over-HTTPS JSON endpoint that performs DNSSEC
 * validation and reports the resulting Authenticated Data (AD) flag. This is
 * the "delv" equivalent without shipping the BIND tools.
 */
final class DohDnsResolver implements DnsResolverInterface
{
    public const DEFAULT_ENDPOINT = 'https://cloudflare-dns.com/dns-query';

    private const TYPE_NAMES = [
        1 => 'A',
        2 => 'NS',
        5 => 'CNAME',
        6 => 'SOA',
        12 => 'PTR',
        15 => 'MX',
        16 => 'TXT',
        28 => 'AAAA',
        33 => 'SRV',
        35 => 'NAPTR',
        43 => 'DS',
        46 => 'RRSIG',
        47 => 'NSEC',
        48 => 'DNSKEY',
        257 => 'CAA',
    ];

    public function __construct(
        private HttpClientInterface $http,
        private string $endpoint = self::DEFAULT_ENDPOINT
    ) {
    }

    public function query(string $name, string $type): DnsAnswer
    {
        $type = strtoupper($type);
        $url = $this->endpoint . '?' . http_build_query(['name' => $name, 'type' => $type]);
        $response = $this->http->request('GET', $url, [
            'headers' => ['accept: application/dns-json'],
            'timeout' => 12,
            'retries' => 1,
        ]);

        if ($response->status === 0) {
            throw new ToolException('upstream_error', 'The DNSSEC resolver is unreachable: ' . trim($response->body));
        }
        if (!$response->successful()) {
            throw new ToolException('upstream_error', 'The DNSSEC resolver returned HTTP ' . $response->status . '.');
        }

        $data = $response->json();
        if ($data === null) {
            throw new ToolException('upstream_error', 'The DNSSEC resolver returned an invalid response.');
        }

        $status = (int) ($data['Status'] ?? 0);
        $statusText = match ($status) {
            0 => 'NOERROR',
            1 => 'FORMERR',
            2 => 'SERVFAIL',
            3 => 'NXDOMAIN',
            5 => 'REFUSED',
            default => 'RCODE_' . $status,
        };

        $records = [];
        foreach ((array) ($data['Answer'] ?? []) as $answer) {
            if (!is_array($answer)) {
                continue;
            }
            $number = (int) ($answer['type'] ?? 0);
            $records[] = new DnsRecord(
                (string) ($answer['name'] ?? $name),
                self::TYPE_NAMES[$number] ?? ('TYPE' . $number),
                isset($answer['TTL']) ? (int) $answer['TTL'] : null,
                (string) ($answer['data'] ?? '')
            );
        }

        $host = parse_url($this->endpoint, PHP_URL_HOST);

        return new DnsAnswer(
            $records,
            (bool) ($data['AD'] ?? false),
            $status,
            $statusText,
            is_string($host) && $host !== '' ? $host : 'DoH'
        );
    }
}
