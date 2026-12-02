<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

final class RdapTool implements ToolInterface
{
    public function __construct(private RdapClient $client)
    {
    }

    public function id(): string
    {
        return 'rdap';
    }

    public function descriptor(): ToolDescriptor
    {
        return new ToolDescriptor(
            'rdap',
            'rdap',
            'Looks a domain, IP network or AS number up in RDAP, the structured replacement for WHOIS.',
            'rdap example.com',
            [
                'target' => ['type' => 'string', 'required' => true, 'description' => 'Domain, IP address or AS number (AS64500).', 'example' => 'example.com'],
            ],
            [
                ['target' => 'example.com'],
                ['target' => '203.0.113.10'],
                ['target' => 'AS64500'],
            ]
        );
    }

    public function run(array $params): ToolResult
    {
        $start = microtime(true);
        $target = ToolTarget::rdapTarget((string) ($params['target'] ?? ''));
        $display = substr($target, (int) strpos($target, ':') + 1);
        $lookup = $this->client->lookup($target);
        $summary = RdapClient::summarize($lookup['data']);

        $records = [];
        foreach ($summary['nameservers'] as $nameserver) {
            $records[] = ['name' => $display, 'type' => 'NS', 'ttl' => null, 'value' => $nameserver];
        }

        $registrar = null;
        if (is_array($summary['registrar'])) {
            $registrar = $summary['registrar']['name'] !== ''
                ? $summary['registrar']['name']
                : ($summary['registrar']['organization'] !== '' ? $summary['registrar']['organization'] : null);
        }

        $raw = json_encode($lookup['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return new ToolResult(
            'rdap',
            $display,
            [
                'object_class' => $summary['object_class'],
                'status' => $summary['status'],
                'registrar' => $registrar,
                'nameservers' => count($summary['nameservers']),
                'dnssec_signed' => $summary['dnssec']['signed'],
                'events' => $summary['events'],
            ],
            ['url' => $lookup['url'], 'rdap' => $summary],
            $records,
            is_string($raw) ? mb_substr($raw, 0, 30000) : '',
            null,
            DigTool::elapsed($start)
        );
    }
}
