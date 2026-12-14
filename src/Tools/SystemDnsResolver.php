<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

/**
 * Uses the resolver configured in the runtime image (dns_get_record), so no
 * external binary is required. DNSSEC validation is not performed here; the
 * "delv" tool delegates that to a validating DNS-over-HTTPS resolver.
 */
final class SystemDnsResolver implements DnsResolverInterface
{
    private const CONSTANTS = [
        'A' => 'DNS_A',
        'AAAA' => 'DNS_AAAA',
        'CNAME' => 'DNS_CNAME',
        'MX' => 'DNS_MX',
        'NS' => 'DNS_NS',
        'TXT' => 'DNS_TXT',
        'SOA' => 'DNS_SOA',
        'SRV' => 'DNS_SRV',
        'CAA' => 'DNS_CAA',
        'NAPTR' => 'DNS_NAPTR',
        'PTR' => 'DNS_PTR',
        'ANY' => 'DNS_ALL',
    ];

    public function query(string $name, string $type): DnsAnswer
    {
        $type = strtoupper($type);
        $constant = self::CONSTANTS[$type] ?? null;
        if ($constant === null) {
            throw new ToolException('invalid_request', 'Unsupported record type for this resolver: ' . $type);
        }

        $raw = @dns_get_record($name, (int) constant($constant));
        if ($raw === false) {
            return new DnsAnswer([], false, 2, 'SERVFAIL', 'system');
        }

        $records = [];
        foreach ($raw as $entry) {
            if (is_array($entry)) {
                $records[] = $this->toRecord($entry);
            }
        }

        if ($records !== []) {
            return new DnsAnswer($records, false, 0, 'NOERROR', 'system');
        }

        $exists = @checkdnsrr($name, 'ANY');
        if ($exists) {
            return new DnsAnswer([], false, 0, 'NODATA', 'system');
        }

        return new DnsAnswer([], false, 3, 'NXDOMAIN', 'system');
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function toRecord(array $entry): DnsRecord
    {
        $type = strtoupper((string) ($entry['type'] ?? ''));
        $value = match ($type) {
            'A' => (string) ($entry['ip'] ?? ''),
            'AAAA' => (string) ($entry['ipv6'] ?? ''),
            'CNAME', 'NS', 'PTR' => (string) ($entry['target'] ?? ''),
            'MX' => trim(sprintf('%s %s', self::text($entry, 'pri'), self::text($entry, 'target'))),
            'TXT' => (string) ($entry['txt'] ?? ''),
            'SOA' => trim(sprintf(
                '%s %s %s %s %s %s %s',
                self::text($entry, 'mname'),
                self::text($entry, 'rname'),
                self::text($entry, 'serial'),
                self::text($entry, 'refresh'),
                self::text($entry, 'retry'),
                self::text($entry, 'expire'),
                self::text($entry, isset($entry['minimum-ttl']) ? 'minimum-ttl' : 'minimum')
            )),
            'SRV' => trim(sprintf(
                '%s %s %s %s',
                self::text($entry, 'prio'),
                self::text($entry, 'weight'),
                self::text($entry, 'port'),
                self::text($entry, 'target')
            )),
            'CAA' => trim(sprintf('%s %s "%s"', self::text($entry, 'flags'), self::text($entry, 'tag'), self::text($entry, 'value'))),
            'NAPTR' => trim(sprintf(
                '%s %s %s %s %s %s',
                self::text($entry, 'order'),
                self::text($entry, 'pref'),
                self::text($entry, 'flags'),
                self::text($entry, 'services'),
                self::text($entry, 'regexp'),
                self::text($entry, 'replacement')
            )),
            default => (string) ($entry['data'] ?? ''),
        };

        return new DnsRecord(
            (string) ($entry['host'] ?? ''),
            $type,
            isset($entry['ttl']) ? (int) $entry['ttl'] : null,
            trim($value)
        );
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function text(array $entry, string $key): string
    {
        return isset($entry[$key]) ? (string) $entry[$key] : '';
    }
}
