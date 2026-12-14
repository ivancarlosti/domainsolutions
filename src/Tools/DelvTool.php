<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

/**
 * DNSSEC validation check.
 *
 * The answer comes from a validating DNS-over-HTTPS resolver, whose AD
 * (Authenticated Data) flag states whether every record in the chain was
 * validated. The raw output labels the result clearly so operators do not
 * confuse it with the local unvalidated resolver used by dig/nslookup.
 */
final class DelvTool implements ToolInterface
{
    public const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'NS', 'TXT', 'SOA', 'SRV', 'CAA', 'NAPTR', 'PTR', 'DS', 'DNSKEY', 'RRSIG'];

    public function __construct(private DnsResolverInterface $resolver)
    {
    }

    public function id(): string
    {
        return 'delv';
    }

    public function descriptor(): ToolDescriptor
    {
        return new ToolDescriptor(
            'delv',
            'delv',
            'Checks whether DNSSEC validates an answer by querying a validating DNS-over-HTTPS resolver and reporting its AD flag.',
            'delv example.com A',
            [
                'target' => ['type' => 'string', 'required' => true, 'description' => 'Domain name to validate.', 'example' => 'example.com'],
                'type' => ['type' => 'string', 'required' => false, 'default' => 'A', 'enum' => self::TYPES, 'description' => 'DNS record type.'],
            ],
            [
                ['target' => 'cloudflare.com', 'type' => 'A'],
                ['target' => 'example.com', 'type' => 'DS'],
            ]
        );
    }

    public function run(array $params): ToolResult
    {
        $start = microtime(true);
        $target = ToolTarget::domain((string) ($params['target'] ?? ''));
        $type = strtoupper(trim((string) ($params['type'] ?? 'A')));
        if ($type === '') {
            $type = 'A';
        }
        if (!in_array($type, self::TYPES, true)) {
            throw new ToolException('invalid_request', 'Unsupported DNSSEC record type: ' . $type . '.');
        }

        $answer = $this->resolver->query($target, $type);
        $records = array_map(static fn (DnsRecord $record): array => $record->toArray(), $answer->records);

        $lines = [
            ';; <<>> Domain Solutions delv <<>> ' . $target . ' ' . $type,
            ';; resolver: ' . $answer->resolver,
            ';; status: ' . $answer->statusText . ', answers: ' . count($answer->records),
            ';; AD (authenticated data): ' . ($answer->authenticated ? 'true' : 'false'),
            '',
        ];
        foreach ($answer->records as $record) {
            $lines[] = sprintf(
                '%-42s %6s %s %-6s %s',
                rtrim($record->name, '.') . '.',
                $record->ttl ?? '-',
                'IN',
                $record->type,
                $record->value
            );
        }
        if ($answer->records === []) {
            $lines[] = ';; no records returned';
        }
        if ($answer->authenticated) {
            $lines[] = ';; fully validated';
        } else {
            $lines[] = ';; the resolver did not mark this answer as DNSSEC-validated';
        }

        return new ToolResult(
            'delv',
            $target,
            [
                'query' => $target,
                'type' => $type,
                'status' => $answer->statusText,
                'count' => count($records),
                'dnssec_validated' => $answer->authenticated,
                'resolver' => $answer->resolver,
            ],
            [],
            $records,
            implode("\n", $lines),
            null,
            DigTool::elapsed($start)
        );
    }
}
