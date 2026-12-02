<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

final class DigTool implements ToolInterface
{
    public const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'NS', 'TXT', 'SOA', 'SRV', 'CAA', 'NAPTR', 'PTR', 'ANY'];

    public function __construct(private DnsResolverInterface $resolver)
    {
    }

    public function id(): string
    {
        return 'dig';
    }

    public function descriptor(): ToolDescriptor
    {
        return new ToolDescriptor(
            'dig',
            'dig',
            'Queries DNS records for a name and shows the record data, TTLs and response status returned by the resolver.',
            'dig example.com MX',
            [
                'target' => ['type' => 'string', 'required' => true, 'description' => 'Domain name to query.', 'example' => 'example.com'],
                'type' => ['type' => 'string', 'required' => false, 'default' => 'A', 'enum' => self::TYPES, 'description' => 'DNS record type.'],
            ],
            [
                ['target' => 'example.com', 'type' => 'A'],
                ['target' => 'example.com', 'type' => 'MX'],
                ['target' => '_dmarc.example.com', 'type' => 'TXT'],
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
            throw new ToolException('invalid_request', 'Unsupported record type: ' . $type . '. Use one of ' . implode(', ', self::TYPES) . '.');
        }

        $answer = $this->resolver->query($target, $type);
        $records = array_map(static fn (DnsRecord $record): array => $record->toArray(), $answer->records);

        return new ToolResult(
            'dig',
            $target,
            [
                'query' => $target,
                'type' => $type,
                'status' => $answer->statusText,
                'count' => count($records),
                'resolver' => $answer->resolver,
                'authenticated' => $answer->authenticated,
            ],
            [],
            $records,
            $this->format($target, $type, $answer),
            null,
            self::elapsed($start)
        );
    }

    private function format(string $target, string $type, DnsAnswer $answer): string
    {
        $lines = [
            ';; <<>> Domain Solutions dig <<>> ' . $target . ' ' . $type,
            ';; status: ' . $answer->statusText . ', answers: ' . count($answer->records),
            ';; server: ' . $answer->resolver,
        ];
        if ($answer->authenticated) {
            $lines[] = ';; flags: ad (validated by the resolver)';
        }
        $lines[] = '';
        foreach ($answer->records as $record) {
            $lines[] = sprintf(
                '%-42s %6s %s %-5s %s',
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

        return implode("\n", $lines);
    }

    public static function elapsed(float $start): int
    {
        return (int) round((microtime(true) - $start) * 1000);
    }
}
