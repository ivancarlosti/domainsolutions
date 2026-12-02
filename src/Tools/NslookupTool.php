<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

use DomainSolutions\Net\IpMatcher;

final class NslookupTool implements ToolInterface
{
    public function __construct(private DnsResolverInterface $resolver)
    {
    }

    public function id(): string
    {
        return 'nslookup';
    }

    public function descriptor(): ToolDescriptor
    {
        return new ToolDescriptor(
            'nslookup',
            'nslookup',
            'Forward lookup for A/AAAA records, or reverse lookup when an IP address is supplied.',
            'nslookup example.com',
            [
                'target' => ['type' => 'string', 'required' => true, 'description' => 'Domain name or IP address. An IP performs a PTR reverse lookup.', 'example' => 'example.com'],
                'type' => ['type' => 'string', 'required' => false, 'description' => 'Optional record type for forward lookups; A and AAAA are queried when omitted.'],
            ],
            [
                ['target' => 'example.com'],
                ['target' => '203.0.113.10'],
                ['target' => 'example.com', 'type' => 'MX'],
            ]
        );
    }

    public function run(array $params): ToolResult
    {
        $start = microtime(true);
        $rawTarget = trim((string) ($params['target'] ?? ''));
        $requested = strtoupper(trim((string) ($params['type'] ?? '')));
        if ($requested !== '' && !in_array($requested, DigTool::TYPES, true)) {
            throw new ToolException('invalid_request', 'Unsupported record type: ' . $requested . '.');
        }

        $reverse = false;
        if (filter_var(IpMatcher::stripZone($rawTarget), FILTER_VALIDATE_IP) !== false) {
            $target = ToolTarget::ip($rawTarget);
            $queryName = ToolTarget::reverseName($target);
            $types = ['PTR'];
            $reverse = true;
        } else {
            $target = ToolTarget::domain($rawTarget);
            $queryName = $target;
            $types = $requested !== '' ? [$requested] : ['A', 'AAAA'];
        }

        $records = [];
        $statuses = [];
        $resolver = 'system';
        foreach ($types as $type) {
            $answer = $this->resolver->query($queryName, $type);
            $resolver = $answer->resolver;
            $statuses[] = $answer->statusText;
            foreach ($answer->records as $record) {
                $records[] = $record->toArray();
            }
        }

        $lines = [
            'Server:  ' . $resolver,
            'Address: ' . $resolver . '#53',
            '',
        ];
        if ($records === []) {
            $lines[] = '*** No records found (' . implode(', ', array_unique($statuses)) . ')';
        } else {
            $lines[] = 'Non-authoritative answer:';
            foreach ($records as $record) {
                $label = match ($record['type']) {
                    'A' => 'Address',
                    'AAAA' => 'IPv6 Address',
                    'PTR' => 'Name',
                    default => (string) $record['type'],
                };
                $lines[] = 'Name:    ' . $record['name'];
                $lines[] = sprintf('%-9s%s', $label . ':', $record['value']);
            }
        }

        return new ToolResult(
            'nslookup',
            $target,
            [
                'query' => $queryName,
                'reverse' => $reverse,
                'types' => $types,
                'status' => implode(', ', array_unique($statuses)),
                'count' => count($records),
                'resolver' => $resolver,
            ],
            [],
            $records,
            implode("\n", $lines),
            null,
            DigTool::elapsed($start)
        );
    }
}
